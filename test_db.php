<?php
require_once __DIR__ . '/config.php';

echo "LOCAL DATABASE CONNECTION SUCCESSFUL<br>";

$result = $conn->query("SELECT DATABASE() AS db");

$row = $result->fetch_assoc();

echo "Database: " . h($row['db']) . "<br>";

echo "MySQL connection is working.";
