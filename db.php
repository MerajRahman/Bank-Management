<?php
$host = 'localhost';
$user = 'root'; // Default XAMPP username
$pass = '';     // Default XAMPP password is empty
$dbname = 'bank'; // The database you created in phpMyAdmin

// Create connection
$conn = new mysqli($host, $user, $pass, $dbname);

// Check connection
if ($conn->connect_error) {
    die("Database Connection Failed: " . $conn->connect_error);
}

// Ensure proper UTF-8 handling (Bangla currency symbol, names, addresses)
if (!$conn->set_charset('utf8mb4')) {
    die("Failed to set UTF-8 charset: " . $conn->error);
}
?>
