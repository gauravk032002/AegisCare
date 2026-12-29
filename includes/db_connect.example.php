<?php
/**
 * Database Connection Configuration Template (XAMPP / Local Development)
 *
 * Setup:
 *   1. Copy this file to `includes/db_connect.php` (ignored by Git).
 *   2. Update the values below if your MySQL/MariaDB server does not use
 *      default XAMPP credentials, or provide matching environment variables:
 *      DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS.
 */

$host     = getenv('DB_HOST') !== false ? getenv('DB_HOST') : 'localhost';
$port     = getenv('DB_PORT') !== false ? getenv('DB_PORT') : '3306';
$dbname   = getenv('DB_NAME') !== false ? getenv('DB_NAME') : 'hms_db';
$username = getenv('DB_USER') !== false ? getenv('DB_USER') : 'root';
$password = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';
$charset  = 'utf8mb4';

$dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $username, $password, $options);
} catch (PDOException $e) {
    // Log technical details server-side without exposing credentials or internals.
    error_log('AegisCare database connection error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to connect to the database. Please check your local configuration and server logs.');
}
