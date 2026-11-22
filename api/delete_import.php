<?php
// api/delete_import.php
// Legacy import-session deletion endpoint, retained unchanged.
// POST: session_id. Its deleteImportSession() dependency is absent from the
// current query layer; current history deletes snapshots through delete_version.php.
// This route does not implement the current single-dataset/version workflow.

require_once __DIR__ . '/../config/bootstrap.php';
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['error' => 'Not authenticated.']);
    exit;
}

$sessionId = isset($_POST['session_id']) ? (int) $_POST['session_id'] : 0;

if ($sessionId <= 0) {
    echo json_encode(['error' => 'Invalid session ID.']);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../queries/import.query.php';

try {
    $deleted = deleteImportSession($pdo, $sessionId, $_SESSION['user_id']);
    if ($deleted) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['error' => 'Import session not found or access denied.']);
    }
} catch (PDOException $e) {
    // Log the underlying SQL error server-side; show the client a generic message.
    error_log('[ProVendor delete_import] ' . $e->getMessage());
    echo json_encode(['error' => 'Database error during delete. Please try again.']);
}
