
<?php
require_once __DIR__ . '/config.php';

header("Content-Type: text/plain; charset=UTF-8");

echo "DATABASE CONNECTION DIAGNOSTIC\n";
echo "================================\n\n";

try {
    $result = $conn->query("
        SELECT
            DATABASE() AS db,
            @@hostname AS hostname,
            @@port AS server_port,
            VERSION() AS server_version
    ");

    $info = $result->fetch_assoc();

    echo "Database: " . $info['db'] . "\n";
    echo "Hostname: " . $info['hostname'] . "\n";
    echo "Server port: " . $info['server_port'] . "\n";
    echo "Server version: " . $info['server_version'] . "\n\n";

    $result = $conn->query("
        SELECT COUNT(*) AS total_logs,
               MAX(id) AS latest_id
        FROM logs
    ");

    $logs = $result->fetch_assoc();

    echo "LOGS TABLE\n";
    echo "Total records: " . $logs['total_logs'] . "\n";
    echo "Latest ID: " . $logs['latest_id'] . "\n\n";

    $result = $conn->query("
        SELECT COUNT(*) AS total_cycles
        FROM sensor_cycles
    ");

    $cycles = $result->fetch_assoc();

    echo "SENSOR CYCLES\n";
    echo "Total cycles: " . $cycles['total_cycles'] . "\n\n";

    $result = $conn->query("
        SELECT COUNT(*) AS total_pending
        FROM sensor_pending
    ");

    $pending = $result->fetch_assoc();

    echo "SENSOR PENDING\n";
    echo "Total pending: " . $pending['total_pending'] . "\n";

} catch (Throwable $e) {
    echo "DATABASE ERROR: " . $e->getMessage();
}
