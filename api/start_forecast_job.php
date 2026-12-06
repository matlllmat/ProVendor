<?php
// api/start_forecast_job.php
// Queues a catalogue-wide forecast and spawns the detached CLI worker that runs
// it, then returns immediately. The browser never waits for the forecasting
// itself — it just polls forecast_job_status.php for progress.
//
// POST (optional): horizon_days — saves it as the user's global horizon first
//                  (used by the onboarding "how far ahead?" step).

require_once __DIR__ . '/../config/env.php';

/**
 * Locate the PHP CLI binary for the given OS family without using php-fpm.
 */
function resolveForecastPhpBinary(string $osFamily = PHP_OS_FAMILY): ?string
{
    if ($osFamily === 'Windows') {
        $phpCandidates = [
            PHP_BINDIR . DIRECTORY_SEPARATOR . 'php.exe',
            // XAMPP layout: <root>\apache\bin\httpd.exe  ->  <root>\php\php.exe
            dirname(PHP_BINARY, 3) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe',
            'C:\\xampp\\php\\php.exe',
        ];
        foreach ($phpCandidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    $configured = trim((string) pv_env('PHP_CLI_BIN', '/usr/bin/php'));
    $phpBinary  = $configured !== '' ? $configured : '/usr/bin/php';
    if (!is_file($phpBinary) || !is_executable($phpBinary)) {
        return null;
    }
    return $phpBinary;
}

/**
 * Build the detached background command string for the forecast CLI worker.
 */
function buildForecastWorkerCommand(string $osFamily, string $phpBinary, string $workerPath, int $jobId): string
{
    $safeJobId = (int) $jobId;

    if ($osFamily === 'Windows') {
        // No output redirection here on purpose: a redirect makes the child hold the
        // pipe cmd hands back, and pclose() then blocks until the whole forecast run
        // finishes — the worker logs to cli/worker.log itself instead.
        $cmd = 'start /B "" '
             . escapeshellarg($phpBinary) . ' '
             . escapeshellarg($workerPath) . ' '
             . escapeshellarg((string) $safeJobId);
        return 'cmd /c ' . $cmd;
    }

    return 'nohup '
         . escapeshellarg($phpBinary) . ' '
         . escapeshellarg($workerPath) . ' '
         . escapeshellarg((string) $safeJobId)
         . ' > /dev/null 2>&1 &';
}

if (!defined('PV_LAUNCHER_HELPERS_ONLY')) {
    require_once __DIR__ . '/../config/bootstrap.php';
    header('Content-Type: application/json');

    if (!isset($_SESSION['user_id'])) {
        echo json_encode(['error' => 'Not authenticated.']);
        exit;
    }

    require_once __DIR__ . '/../config/db.php';
    require_once __DIR__ . '/../queries/user.query.php';
    require_once __DIR__ . '/../queries/job.query.php';

    $userId = (int) $_SESSION['user_id'];

    // Optional horizon update (onboarding sends this; Settings saves it separately).
    if (isset($_POST['horizon_days'])) {
        $days = (int) $_POST['horizon_days'];
        if ($days < 1 || $days > 60) {
            echo json_encode(['error' => 'Forecast range must be between 1 and 60 days.']);
            exit;
        }
        setForecastHorizon($pdo, $userId, $days);
    }

    // Don't let two workers fight over the same products.
    if (hasActiveForecastJob($pdo, $userId)) {
        $job = getLatestForecastJob($pdo, $userId);
        echo json_encode([
            'success'      => true,
            'already'      => true,
            'job_id'       => (int) $job['id'],
            'message'      => 'A forecast run is already in progress.',
        ]);
        exit;
    }

    $horizon = getForecastHorizon($pdo, $userId);

    $total = (int) $pdo->query('SELECT COUNT(*) FROM products WHERE user_id = ' . $userId)->fetchColumn();
    if ($total === 0) {
        echo json_encode(['error' => 'No products to forecast. Import sales data first.']);
        exit;
    }

    $jobId = createForecastJob($pdo, $userId, $horizon, $total);

    // Everything from the session has been read. Release the session lock before
    // spawning: PHP holds it for the whole request, so any hiccup in the spawn would
    // otherwise block this user's other requests (the progress poll included).
    session_write_close();

    $worker = realpath(__DIR__ . '/../cli/forecast_worker.php');
    if ($worker === false) {
        failForecastJob($pdo, $jobId, 'forecast_worker.php is missing.');
        echo json_encode(['error' => 'The background forecast worker is missing.']);
        exit;
    }

    $phpBinary = resolveForecastPhpBinary(PHP_OS_FAMILY);
    if ($phpBinary === null) {
        failForecastJob($pdo, $jobId, 'Could not locate an executable PHP CLI binary to run the forecast worker.');
        echo json_encode(['error' => 'Could not locate PHP CLI to run the background forecast.']);
        exit;
    }

    $cmd = buildForecastWorkerCommand(PHP_OS_FAMILY, $phpBinary, $worker, $jobId);

    if (PHP_OS_FAMILY === 'Windows') {
        $handle = function_exists('popen') ? popen($cmd, 'r') : false;
        if ($handle === false) {
            failForecastJob($pdo, $jobId, 'Could not start the background forecast worker.');
            echo json_encode(['error' => 'Could not start the background forecast worker.']);
            exit;
        }
        pclose($handle);
    } else {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (!function_exists('exec') || in_array('exec', $disabled, true)) {
            failForecastJob($pdo, $jobId, 'exec() is disabled on this server; cannot launch the forecast worker.');
            echo json_encode(['error' => 'Background forecasting is unavailable because exec() is disabled on this server.']);
            exit;
        }
        $execOut  = [];
        $execCode = 0;
        exec($cmd, $execOut, $execCode);
        if ($execCode !== 0) {
            failForecastJob($pdo, $jobId, 'Could not start the background forecast worker (exit code ' . $execCode . ').');
            echo json_encode(['error' => 'Could not start the background forecast worker.']);
            exit;
        }
    }

    echo json_encode([
        'success' => true,
        'job_id'  => $jobId,
        'total'   => $total,
        'horizon' => $horizon,
    ]);
}
