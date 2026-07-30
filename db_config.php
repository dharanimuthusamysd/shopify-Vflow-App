<?php
// db_config.php - MINIMAL VERSION (Connection Only)
$host = 'your_host_here';
$dbname = 'your_dbname_here';
$username = 'your_username_here';
$password = 'your_password_here';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    error_log("Database Connection Failed: " . $e->getMessage());
    die("Database Connection Error. Please try again later.");
}
?>