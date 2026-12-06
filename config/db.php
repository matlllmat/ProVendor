<?php
// config/db.php
// PDO connection — included by any page that needs DB access.
require_once __DIR__ . '/env.php';

$host = (string) pv_env('DB_HOST', 'localhost');
$db = (string) pv_env('DB_NAME', 'provendor');
$user = (string) pv_env('DB_USER', 'root');
$pass = (string) pv_env('DB_PASS', '');
$charset = 'utf8mb4';

// A product can have several categories (product_categories). These fragments
// are for queries where the product table is aliased "p".
const PRODUCT_CATEGORIES_SQL = "(SELECT GROUP_CONCAT(pc.category ORDER BY pc.position SEPARATOR ', ')
                                 FROM product_categories pc WHERE pc.product_id = p.id)";
const PRODUCT_IN_CATEGORY_SQL = 'EXISTS (SELECT 1 FROM product_categories pc WHERE pc.product_id = p.id AND pc.category = ?)';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) { 
    throw new PDOException($e->getMessage(), (int) $e->getCode());
}