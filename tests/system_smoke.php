<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Run: C:\xampp\php\php.exe tests/system_smoke.php
// Full-schema import/history checks in a disposable database; no real store writes.
ob_start();
session_save_path(sys_get_temp_dir());
$_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/../config/bootstrap.php';
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../queries/user.query.php';
require __DIR__ . '/../queries/version.query.php';
require __DIR__ . '/../queries/import.query.php';
$testAdmin = $pdo;
$testDatabase = 'provendor_system_test_' . bin2hex(random_bytes(6));
$testAdmin->exec('CREATE DATABASE `' . $testDatabase . '` CHARACTER SET utf8mb4');
$testTemp = null;
$testChecks = 0;
function systemCheck(bool $ok, string $message): void {
    global $testChecks;
    if (!$ok) throw new RuntimeException($message);
    $testChecks++;
}
try {
    $pdo = new PDO("mysql:host=$host;dbname=$testDatabase;charset=utf8mb4", $user, $pass, $options);
    $testSchema = file_get_contents(__DIR__ . '/../config/schema.sql');
    $testSchema = preg_replace('/^CREATE DATABASE provendor[^\n]*;/m', '', $testSchema);
    $testSchema = str_replace('USE provendor;', 'USE `' . $testDatabase . '`;', $testSchema);
    $pdo->exec($testSchema);
    $testUserId = createUser($pdo, 'Fixture Owner', 'Fixture Store', 'fixture@example.invalid', password_hash('FixturePassword!42', PASSWORD_DEFAULT));
    $_SESSION['user_id'] = $testUserId;
    $testTemp = tempnam(sys_get_temp_dir(), 'provendor_csv_');
    file_put_contents($testTemp, "Date,Product,Quantity,Category,SKU,Cost Price,Selling Price\n2025-01-01,Alpha,2,Food,A1,10,15\n2025-01-01,Alpha,3,Food,A1,10,15\n2025-01-02,Alpha,4,Food,A1,12,18\n2025-01-01,Beta,5,Drink,B1,20,30\n2025-01-01,,1,Food,X1,1,2\n2099-01-01,Gamma,1,Food,G1,1,2\n");
    $_SESSION['temp_csv'] = $testTemp;
    $_SESSION['temp_csv_name'] = 'Fixture sales';
    $_POST = ['mapping' => json_encode(['date' => 'Date', 'product' => 'Product', 'quantity' => 'Quantity', 'category' => ['Category'], 'sku' => 'SKU', 'cost' => 'Cost Price', 'price' => 'Selling Price']), 'date_format' => 'auto'];
    ob_start(); require __DIR__ . '/../api/preflight.php';
    $testPreview = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    systemCheck($testPreview['summary']['new'] === 3, 'Preview must aggregate duplicate product/day rows.');
    systemCheck($testPreview['summary']['invalid'] === 2, 'Preview must flag missing products and future sales.');
    $testPayload = array_values(array_filter($testPreview['rows'], fn($row) => $row['status'] !== 'invalid'));
    systemCheck(count($testPayload) === 3, 'Exactly three records should be importable.');
    $testFirstAlpha = array_values(array_filter($testPayload, fn($row) => $row['product'] === 'Alpha' && $row['date'] === '2025-01-01'))[0];
    systemCheck($testFirstAlpha['qty'] === 5, 'Duplicate sales quantities must sum correctly.');
    $_POST = ['rows' => json_encode($testPayload), 'csv_rows' => 6];
    ob_start(); require __DIR__ . '/../api/import.php';
    $testImport = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    systemCheck(!empty($testImport['success']) && $testImport['rows'] === 3 && $testImport['products'] === 2, 'Valid preview must import.');
    systemCheck((int) $pdo->query('SELECT SUM(quantity_sold) FROM sales')->fetchColumn() === 14, 'Stored quantities must match the preview.');
    systemCheck((float) $pdo->query("SELECT cost_price FROM products WHERE name='Alpha'")->fetchColumn() === 12.0, 'Latest dated price must be applied.');
    $testFirstVersion = $testImport['version_id'];
    systemCheck(count(listDatasetVersions($pdo, $testUserId)) === 1, 'Import must save a version.');
    systemCheck((int) $pdo->query('SELECT COUNT(*) FROM sales_snapshots')->fetchColumn() === 3, 'Version must snapshot every sales record.');
    systemCheck((int) $pdo->query('SELECT COUNT(*) FROM version_product_snapshots')->fetchColumn() === 2, 'Version must snapshot product prices.');
    systemCheck(count(getVersionSalesForExport($pdo, $testUserId, $testFirstVersion)) === 3, 'Saved version must be exportable.');
    systemCheck(count(getVersionSalesForExport($pdo, $testUserId + 1, $testFirstVersion)) === 0, 'Another user must not export the version.');

    $_POST = ['rows' => json_encode([['rowNum' => 2, 'date' => '2025-02-01', 'product' => 'Gamma', 'qty' => 7, 'sku' => 'G1', 'category' => 'New', 'cost' => 5, 'price' => 8]]), 'csv_rows' => 1];
    ob_start(); require __DIR__ . '/../api/import.php';
    $testSecond = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    systemCheck(!empty($testSecond['success']) && $testSecond['replaced_rows'] === 3, 'Second import must replace the current dataset.');
    systemCheck((int) $pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn() === 1, 'Replacement must leave only the incoming sales.');
    systemCheck((int) $pdo->query('SELECT COUNT(*) FROM products WHERE is_active=0')->fetchColumn() === 2, 'Products absent from replacement must become inactive.');
    systemCheck(count(listDatasetVersions($pdo, $testUserId)) === 2, 'Both versions must remain in history.');
    systemCheck((int) $pdo->query('SELECT COUNT(*) FROM dataset_versions WHERE is_current=1')->fetchColumn() === 1, 'Exactly one version must be current.');

    $pdo->beginTransaction();
    restoreSalesFromSnapshot($pdo, $testUserId, $testFirstVersion);
    restoreProductPrices($pdo, $testUserId, $testFirstVersion);
    syncProductsActiveToSales($pdo, $testUserId);
    setCurrentVersion($pdo, $testUserId, $testFirstVersion);
    $pdo->commit();
    systemCheck((int) $pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn() === 3, 'Restore must recover the original three sales.');
    systemCheck((int) $pdo->query('SELECT SUM(quantity_sold) FROM sales')->fetchColumn() === 14, 'Restore must recover original quantities.');
    systemCheck((int) $pdo->query('SELECT COUNT(*) FROM products WHERE is_active=1')->fetchColumn() === 2, 'Restore must reactivate exactly the original products.');
    systemCheck((int) $pdo->query('SELECT id FROM dataset_versions WHERE is_current=1')->fetchColumn() === $testFirstVersion, 'Restored version must be current.');
    $testMessage = "PASS: $testChecks full-schema import/history checks (CSV preview, invalid rows, aggregation, prices, replacement, snapshots, export ownership and restore).\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pdo = null;
    $testAdmin->exec('DROP DATABASE `' . $testDatabase . '`');
    if ($testTemp && is_file($testTemp)) unlink($testTemp);
    session_destroy();
    ob_end_clean();
}
echo $testMessage;
