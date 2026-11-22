<?php
// pages/reports.logic.php
// Retained loader for the former standalone Reports page. reports.view.php now
// redirects to the Reports tab; active report loading lives in import.logic.php.

require_once __DIR__ . '/../config/bootstrap.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/pages/login.view.php');
    exit;
}

// Respect SHOW_ACCURACY_FEATURES if this retained loader is included directly.
if (!SHOW_ACCURACY_FEATURES) {
    header('Location: ' . BASE_URL . '/pages/dashboard.view.php');
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../queries/forecast.query.php';
require_once __DIR__ . '/../queries/user.query.php';

$_rUser   = getUserById($pdo, $_SESSION['user_id']);
$userName = $_rUser ? $_rUser['name'] : 'Store Owner';

// Catalogue-level accuracy snapshot — pooled WAPE and volume-weighted MAE
// across all evaluated products. This is the number to cite for "system accuracy."
$catalogueAccuracy = getCatalogueAccuracy($pdo, $_SESSION['user_id']);

// Per-product breakdown — surfaces which products are dragging the average
// down so the diagnosis is concrete rather than aggregate.
$productBreakdown  = getProductAccuracyBreakdown($pdo, $_SESSION['user_id']);
