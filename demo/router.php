<?php
// demo/router.php
// Router for PHP built-in server during the one-time demo:
//   php -S 127.0.0.1:8080 -t <project-root> demo/router.php
// Denies internal/sensitive paths with 404 and serves only public app files.

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path    = rawurldecode(is_string($uriPath) ? $uriPath : '/');
$path    = str_replace('\\', '/', $path);
$path    = '/' . ltrim($path, '/');

$segments = array_values(array_filter(explode('/', $path), static fn($s) => $s !== ''));

// Block dotfiles/dotdirs anywhere (.git, .env, .htaccess, etc.)
foreach ($segments as $seg) {
    if (str_starts_with($seg, '.')) {
        http_response_code(404);
        exit;
    }
}

// Block non-public top-level folders
$blockedDirs = [
    'config',
    'includes',
    'cli',
    'python',
    'creds',
    'tests',
    'docs',
    'uploads',
    'queries',
    'vendor',
    'deploy',
    'demo',
    'notes',
];

if (!empty($segments) && in_array(strtolower($segments[0]), $blockedDirs, true)) {
    http_response_code(404);
    exit;
}

// Block sensitive or documentation file names/extensions anywhere
$basename = $segments ? strtolower(end($segments)) : '';
if ($basename !== '') {
    $blockedExact = ['agents.md', 'claude.md', 'composer.json', 'composer.lock'];
    if (in_array($basename, $blockedExact, true) || str_starts_with($basename, 'composer.')) {
        http_response_code(404);
        exit;
    }
    if (preg_match('/\.(sql|log|md|lock)$/i', $basename) === 1) {
        http_response_code(404);
        exit;
    }
}

// Entry route
if ($path === '/' || $path === '/index.php') {
    require __DIR__ . '/../index.php';
    return true;
}

// Serve static assets and public PHP scripts normally
return false;
