<?php
// Project: datalogger9_local
// get_cycle.php
// ESP0002 and ESP0003 obtain the latest active cycle
// created by ESP0001.

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/config.php';

function reply($code, $data) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

try {
    // Only GET requests are accepted.
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        reply(405, [
            'ok' => false,
            'error' => 'GET requests only'
        ]);
    }

    // Validate API token.
    $expected = trim((string)getenv('ESP_API_TOKEN'));
    $provided = trim((string)($_SERVER['HTTP_X_API_TOKEN'] ?? ''));

    if ($expected === '' || !hash_equals($expected, $provided)) {
        reply(401, [
            'ok' => false,
            'error' => 'Invalid API token'
        ]);
    }

    // Verify database connection.
    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new Exception('Database connection unavailable');
    }

    // Find the latest incomplete cycle created within 120 seconds.
    $sql = "
        SELECT cycle_id
        FROM sensor_cycles
        WHERE completed = 0
          AND created_at >= DATE_SUB(NOW(), INTERVAL 120 SECOND)
        ORDER BY created_at DESC, cycle_id DESC
        LIMIT 1
    ";

    $result = $conn->query($sql);

    $row = $result->fetch_assoc();

    if (!$row) {
        reply(200, [
            'ok' => false,
            'available' => false,
            'message' => 'Waiting for ESP0001 to start a cycle'
        ]);
    }

    reply(200, [
        'ok' => true,
        'available' => true,
        'cycle_id' => (string)$row['cycle_id']
    ]);

} catch (Throwable $e) {

    error_log('get_cycle.php: ' . $e->getMessage());

    reply(500, [
        'ok' => false,
        'error' => 'Server error'
    ]);
}
