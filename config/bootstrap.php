<?php
// config/bootstrap.php
// Loaded at the top of every entry point. Sets BASE_URL, starts the session,
// generates a session CSRF token, and verifies it except on GET/HEAD/OPTIONS.
// Load with require_once because verify_csrf() is declared in this file.

require_once __DIR__ . '/env.php';

if (!defined('BASE_URL')) {
    $appBaseUrl = pv_env('APP_BASE_URL', '/ProVendor');
    define('BASE_URL', rtrim((string) $appBaseUrl, '/'));
}

// PHP date helpers use the application's Asia/Manila timezone. The CLI forecast
// worker sets the same timezone separately; this does not configure MySQL time.
date_default_timezone_set('Asia/Manila');

// ── Feature flag: forecast-accuracy reporting ────────────────────────────────
// Enables the Settings Reports tab, its legacy redirect, and dashboard accuracy
// output. The Forecast page separately disables its per-product accuracy panel;
// this flag does not override that page-specific setting.
if (!defined('SHOW_ACCURACY_FEATURES')) {
    define('SHOW_ACCURACY_FEATURES', true);
}

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (string) pv_env('APP_FORCE_HTTPS', '0') === '1';
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// One opaque token per session — used by both AJAX (X-CSRF-Token header,
// injected by assets/global_js/csrf.js) and the login form (hidden input).
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Validate the session token for methods other than GET / HEAD / OPTIONS.
// Those three methods bypass verification regardless of endpoint side effects.
function verify_csrf(): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) return;

    $sent     = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
    $expected = $_SESSION['csrf_token']       ?? '';

    if ($expected === '' || !hash_equals($expected, (string) $sent)) {
        http_response_code(403);
        // API endpoints return JSON so the client can show a friendly error;
        // page POSTs (login form) get plain text since there's no JS handler.
        $isApi = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
        if ($isApi) {
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Invalid CSRF token. Please refresh the page and try again.']);
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Invalid CSRF token. Please refresh the page and try again.';
        }
        exit;
    }
}

verify_csrf();
