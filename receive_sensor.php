<?php
/*
 * DATALOGGER11 REMOTE - receive_sensor.php
 * Age-based cleanup of sensor_pending while preserving recent retry responses.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/config.php';

function reply(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function getCycleReadings(mysqli $conn, string $cycleId): array {
    $stmt = $conn->prepare(
        'SELECT device_id, sensor_value, sample_epoch, timezone
         FROM sensor_pending WHERE cycle_id = ?'
    );
    $stmt->bind_param('s', $cycleId);
    $stmt->execute();
    $stmt->bind_result($deviceId, $sensorValue, $sampleEpoch, $timezone);
    $readings = [];
    while ($stmt->fetch()) {
        $readings[$deviceId] = [
            'device_id' => $deviceId,
            'sensor_value' => $sensorValue,
            'sample_epoch' => $sampleEpoch,
            'timezone' => $timezone
        ];
    }
    $stmt->close();
    return $readings;
}

/*
 * Keep completed-cycle readings for 1 hour for retry responses.
 * Remove pending readings from incomplete cycles after 10 minutes.
 * Remove orphan pending readings after 10 minutes.
 * This function never deletes from logs or sensor_cycles.
 */
function cleanupOldPending(mysqli $conn): array {
    $conn->query("
        DELETE FROM sensor_pending
        WHERE received_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)
          AND cycle_id IN (
              SELECT cycle_id FROM sensor_cycles
              WHERE completed = 1
                AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)
          )
    ");
    $completedDeleted = $conn->affected_rows;

    $conn->query("
        DELETE FROM sensor_pending
        WHERE received_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)
          AND cycle_id IN (
              SELECT cycle_id FROM sensor_cycles
              WHERE completed = 0
                AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)
          )
    ");
    $incompleteDeleted = $conn->affected_rows;

    $conn->query("
        DELETE FROM sensor_pending
        WHERE received_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)
          AND cycle_id NOT IN (SELECT cycle_id FROM sensor_cycles)
    ");
    $orphanDeleted = $conn->affected_rows;

    return [
        'completed_pending_deleted' => $completedDeleted,
        'incomplete_pending_deleted' => $incompleteDeleted,
        'orphan_pending_deleted' => $orphanDeleted
    ];
}

function sendCompletedResponse(
    mysqli $conn,
    string $cycleId,
    string $requestDevice,
    ?string $completedBy
): void {
    $readings = getCycleReadings($conn, $cycleId);
    foreach (['ESP0001', 'ESP0002', 'ESP0003'] as $requiredDevice) {
        if (!isset($readings[$requiredDevice])) {
            reply(500, [
                'ok' => false,
                'error' => 'Cycle is marked completed but a controller reading is missing.',
                'missing_device' => $requiredDevice,
                'cycle_id' => $cycleId
            ]);
        }
    }

    $epoch = (int)$readings['ESP0001']['sample_epoch'];
    reply(200, [
        'ok' => true,
        'received' => 3,
        'required' => 3,
        'completed' => true,
        'cycle_id' => $cycleId,
        'completed_by' => $completedBy,
        'save_local' => ($requestDevice === 'ESP0001'),
        'value1' => (string)$readings['ESP0001']['sensor_value'],
        'value2' => (string)$readings['ESP0002']['sensor_value'],
        'value3' => (string)$readings['ESP0003']['sensor_value'],
        'sample_epoch' => $epoch,
        'timezone' => (string)$readings['ESP0001']['timezone'],
        'timestamp_utc' => gmdate('Y-m-d H:i:s', $epoch),
        'message' => 'Completed cycle data returned successfully'
    ]);
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        reply(405, ['ok' => false, 'error' => 'POST requests only']);
    }

    $expected = trim((string)getenv('ESP_API_TOKEN'));
    $provided = trim((string)($_SERVER['HTTP_X_API_TOKEN'] ?? ''));
    if ($expected === '' || !hash_equals($expected, $provided)) {
        reply(401, ['ok' => false, 'error' => 'Invalid API token']);
    }

    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new RuntimeException('Database connection unavailable');
    }
    $conn->query("SET time_zone = '+00:00'");

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        reply(400, ['ok' => false, 'error' => 'Invalid JSON request']);
    }

    $device = trim((string)($input['device_id'] ?? ''));
    $value = trim((string)($input['value'] ?? ''));
    $cycleId = trim((string)($input['cycle_id'] ?? ''));
    $timezone = trim((string)($input['timezone'] ?? ''));
    $sampleEpoch = filter_var($input['sample_epoch'] ?? null, FILTER_VALIDATE_INT);

    if (!in_array($device, ['ESP0001', 'ESP0002', 'ESP0003'], true)) {
        reply(400, ['ok' => false, 'error' => 'Unknown device ID']);
    }
    if ($value === '' || !is_numeric($value) || strlen($value) > 50) {
        reply(400, ['ok' => false, 'error' => 'Invalid sensor value']);
    }
    if ($cycleId === '' || !ctype_digit($cycleId) ||
        $sampleEpoch === false || $sampleEpoch <= 0) {
        reply(400, ['ok' => false, 'error' => 'Invalid cycle ID or sample epoch']);
    }
    try {
        new DateTimeZone($timezone);
    } catch (Throwable $e) {
        reply(400, ['ok' => false, 'error' => 'Invalid or missing timezone']);
    }

    $requiredColumns = [
        'sensor_cycles' => ['cycle_id', 'completed', 'created_at'],
        'sensor_pending' => [
            'cycle_id', 'device_id', 'sensor_value',
            'sample_epoch', 'timezone', 'received_at'
        ],
        'logs' => [
            'value1', 'value2', 'value3', 'Date',
            'Time', 'TimeStamp', 'timezone', 'device_id'
        ]
    ];
    $hasCompletedBy = false;

    foreach ($requiredColumns as $table => $columns) {
        $found = [];
        $result = $conn->query('SHOW COLUMNS FROM `' . $conn->real_escape_string($table) . '`');
        while ($column = $result->fetch_assoc()) {
            $found[] = $column['Field'];
        }
        $missing = array_values(array_diff($columns, $found));
        if ($missing) {
            reply(500, [
                'ok' => false,
                'error' => 'Database table structure mismatch',
                'table' => $table,
                'missing_columns' => $missing
            ]);
        }
        if ($table === 'sensor_cycles') {
            $hasCompletedBy = in_array('completed_by', $found, true);
        }
    }

    // Run delayed cleanup before processing this reading.
    $cleanup = cleanupOldPending($conn);

    $conn->begin_transaction();

    $selectSql = $hasCompletedBy
        ? 'SELECT completed, created_at, completed_by FROM sensor_cycles WHERE cycle_id = ? FOR UPDATE'
        : 'SELECT completed, created_at FROM sensor_cycles WHERE cycle_id = ? FOR UPDATE';
    $stmt = $conn->prepare($selectSql);
    $stmt->bind_param('s', $cycleId);
    $stmt->execute();

    $completedByValue = null;
    if ($hasCompletedBy) {
        $stmt->bind_result($cycleCompleted, $createdAt, $completedByValue);
    } else {
        $stmt->bind_result($cycleCompleted, $createdAt);
    }
    $cycleFound = $stmt->fetch();
    $stmt->close();

    if (!$cycleFound) {
        $conn->rollback();
        reply(409, [
            'ok' => false,
            'error' => 'Cycle not found. Obtain a current cycle ID.',
            'cycle_id' => $cycleId
        ]);
    }

    if ((int)$cycleCompleted === 1) {
        $conn->commit();
        sendCompletedResponse(
            $conn,
            $cycleId,
            $device,
            $hasCompletedBy && $completedByValue !== null
                ? (string)$completedByValue : null
        );
    }

    $created = strtotime((string)$createdAt . ' UTC');
    if ($created === false || (time() - $created) > 120 || (time() - $created) < -30) {
        $conn->rollback();
        reply(409, [
            'ok' => false,
            'error' => 'Cycle expired or has an invalid creation time. Wait for a new cycle.',
            'cycle_id' => $cycleId
        ]);
    }

    $stmt = $conn->prepare(
        'INSERT INTO sensor_pending
            (cycle_id, device_id, sensor_value, sample_epoch, timezone)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            sensor_value = VALUES(sensor_value),
            sample_epoch = VALUES(sample_epoch),
            timezone = VALUES(timezone),
            received_at = CURRENT_TIMESTAMP'
    );
    $stmt->bind_param('sssis', $cycleId, $device, $value, $sampleEpoch, $timezone);
    $stmt->execute();
    $stmt->close();

    $stmt = $conn->prepare(
        'SELECT COUNT(DISTINCT device_id) FROM sensor_pending WHERE cycle_id = ?'
    );
    $stmt->bind_param('s', $cycleId);
    $stmt->execute();
    $stmt->bind_result($received);
    $stmt->fetch();
    $stmt->close();
    $received = (int)$received;

    if ($received < 3) {
        $conn->commit();
        reply(200, [
            'ok' => true,
            'received' => $received,
            'required' => 3,
            'completed' => false,
            'save_local' => false,
            'cycle_id' => $cycleId,
            'message' => 'Waiting for remaining controller readings',
            'cleanup' => $cleanup
        ]);
    }

    $readings = getCycleReadings($conn, $cycleId);
    foreach (['ESP0001', 'ESP0002', 'ESP0003'] as $requiredDevice) {
        if (!isset($readings[$requiredDevice])) {
            $conn->commit();
            reply(200, [
                'ok' => true,
                'received' => count($readings),
                'required' => 3,
                'completed' => false,
                'save_local' => false,
                'cycle_id' => $cycleId,
                'message' => 'Waiting for all three controller readings',
                'cleanup' => $cleanup
            ]);
        }
    }

    $masterEpoch = (int)$readings['ESP0001']['sample_epoch'];
    $masterTimezone = (string)$readings['ESP0001']['timezone'];
    $localDateTime = (new DateTimeImmutable('@' . $masterEpoch))
        ->setTimezone(new DateTimeZone($masterTimezone));
    $dateValue = $localDateTime->format('Y-m-d');
    $timeValue = $localDateTime->format('H:i:s');
    $utcTimestamp = gmdate('Y-m-d H:i:s', $masterEpoch);

    $value1 = (string)$readings['ESP0001']['sensor_value'];
    $value2 = (string)$readings['ESP0002']['sensor_value'];
    $value3 = (string)$readings['ESP0003']['sensor_value'];
    $allDevices = 'ESP0001,ESP0002,ESP0003';

    $stmt = $conn->prepare(
        'INSERT INTO logs
            (value1, value2, value3, `Date`, `Time`, `TimeStamp`, timezone, device_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param(
        'ssssssss',
        $value1, $value2, $value3, $dateValue,
        $timeValue, $utcTimestamp, $masterTimezone, $allDevices
    );
    $stmt->execute();
    $logId = $conn->insert_id;
    $stmt->close();

    $completedBy = $device;
    if ($hasCompletedBy) {
        $stmt = $conn->prepare(
            'UPDATE sensor_cycles SET completed = 1, completed_by = ? WHERE cycle_id = ?'
        );
        $stmt->bind_param('ss', $completedBy, $cycleId);
    } else {
        $stmt = $conn->prepare(
            'UPDATE sensor_cycles SET completed = 1 WHERE cycle_id = ?'
        );
        $stmt->bind_param('s', $cycleId);
    }
    $stmt->execute();
    $stmt->close();

    // Pending rows remain temporarily for safe retry responses.
    $conn->commit();

    reply(200, [
        'ok' => true,
        'received' => 3,
        'required' => 3,
        'completed' => true,
        'cycle_id' => $cycleId,
        'completed_by' => $completedBy,
        'save_local' => ($device === 'ESP0001'),
        'log_id' => $logId,
        'value1' => $value1,
        'value2' => $value2,
        'value3' => $value3,
        'sample_epoch' => $masterEpoch,
        'timezone' => $masterTimezone,
        'timestamp_utc' => $utcTimestamp,
        'message' => 'Combined row inserted into logs',
        'cleanup' => $cleanup
    ]);

} catch (Throwable $e) {
    if (isset($conn) && $conn instanceof mysqli) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
    }
    error_log(
        'receive_sensor.php ERROR: ' . $e->getMessage() .
        ' in ' . $e->getFile() . ':' . $e->getLine()
    );
    reply(500, [
        'ok' => false,
        'error' => 'Server processing failed. Check Render PHP logs.',
        'detail' => $e->getMessage(),
        'line' => $e->getLine()
    ]);
}
