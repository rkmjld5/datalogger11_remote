<?php
/*
 * DATALOGGER11 REMOTE - Database connection verification
 * Upload beside config.php and open /db_check.php in a browser.
 * This file is read-only. It does not insert, update, or delete records.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

require_once __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new RuntimeException('Database connection is unavailable.');
    }

    $identityResult = $conn->query(
        "SELECT USER() AS connection_user,
                CURRENT_USER() AS authenticated_user,
                DATABASE() AS database_name,
                @@hostname AS server_name,
                @@port AS server_port"
    );
    $identity = $identityResult->fetch_assoc();

    $logs = $conn->query(
        "SELECT COUNT(*) AS total_logs, COALESCE(MAX(id), 0) AS latest_log_id
         FROM logs"
    )->fetch_assoc();

    $cycles = $conn->query(
        "SELECT COUNT(*) AS total_cycles FROM sensor_cycles"
    )->fetch_assoc();

    $pending = $conn->query(
        "SELECT COUNT(*) AS pending_readings FROM sensor_pending"
    )->fetch_assoc();

    echo json_encode([
        'ok' => true,
        'message' => 'This is the database connection currently used by the Render website.',
        'connection' => $identity,
        'counts' => [
            'logs' => (int)$logs['total_logs'],
            'latest_log_id' => (string)$logs['latest_log_id'],
            'sensor_cycles' => (int)$cycles['total_cycles'],
            'sensor_pending' => (int)$pending['pending_readings']
        ],
        'read_only' => true
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    error_log('db_check.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'message' => 'Database check failed. Check Render logs and database settings.'
    ], JSON_PRETTY_PRINT);
}
