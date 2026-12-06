<?php
// api/logout.php
// Clears session data and the session cookie. The UI calls it using POST so
// bootstrap.php validates the CSRF token. This handler itself has no method guard;
// bootstrap skips CSRF verification for GET, HEAD, and OPTIONS.

require_once __DIR__ . '/../config/bootstrap.php';
header('Content-Type: application/json');

// Clear all session data, drop the cookie, then destroy the session entirely.
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $params['path'],
        'domain'   => $params['domain'],
        'secure'   => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
}
session_destroy();

echo json_encode(['success' => true]);
