<?php
require_once __DIR__ . '/config.php';

$result = $conn->query("
    SELECT
        USER() AS connection_user,
        CURRENT_USER() AS authenticated_user,
        DATABASE() AS database_name
");

$row = $result->fetch_assoc();

echo "<pre>";
print_r($row);
echo "</pre>";
