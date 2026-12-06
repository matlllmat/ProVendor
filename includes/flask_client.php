<?php
// includes/flask_client.php
// Calls the Python server running on this machine.
//
// Uses PHP HTTP streams rather than the curl extension. The explicit IPv4
// loopback address avoids localhost resolving to an unavailable IPv6 listener.

require_once __DIR__ . '/../config/env.php';

if (!defined('FLASK_BASE_URL')) {
    $flaskBaseUrl = pv_env('FLASK_BASE_URL', 'http://127.0.0.1:5000');
    define('FLASK_BASE_URL', rtrim((string) ($flaskBaseUrl !== '' ? $flaskBaseUrl : 'http://127.0.0.1:5000'), '/'));
}

// POSTs a JSON string. Returns [?string $body, int $status, ?string $error], where
// $error is set only when the server couldn't be reached or didn't answer in time.
function flaskRequest(string $path, string $json, int $timeout): array
{
    $context = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n",
        'content'       => $json,
        'timeout'       => $timeout,
        'ignore_errors' => true,        // still read the body of a 4xx or 5xx reply
    ]]);

    $body = @file_get_contents(FLASK_BASE_URL . $path, false, $context);
    if ($body === false) {
        return [null, 0, error_get_last()['message'] ?? 'No response from the Python server.'];
    }

    $headers = function_exists('http_get_last_response_headers')
        ? (http_get_last_response_headers() ?? [])
        : ($http_response_header ?? []);
    preg_match('#^HTTP/\S+\s+(\d+)#', $headers[0] ?? '', $match);

    return [$body, (int) ($match[1] ?? 0), null];
}
