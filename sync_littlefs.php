
<?php
// DATALOGGER11_REMOTE - LittleFS historical CSV synchronization

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('UTC');

require_once __DIR__ . '/config.php';

function syncReply(int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function normalizeDate(string $date): string {
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if ($d && $d->format('Y-m-d') === $date) return $date;

    $d = DateTime::createFromFormat('!d-m-Y', $date);
    if ($d && $d->format('d-m-Y') === $date) return $d->format('Y-m-d');

    throw new InvalidArgumentException('Invalid Date format');
}

function appendServerCsv(
    string $csvFile,
    string $value1,
    string $value2,
    string $value3,
    string $date,
    string $time,
    string $timestamp,
    string $timezone,
    string $deviceId
): array {
    $header = ['id','value1','value2','value3','Date','Time','TimeStamp','timezone','device_id'];

    $fp = @fopen($csvFile, 'c+');
    if ($fp === false) throw new RuntimeException('Cannot open server sensor_data.csv');

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        throw new RuntimeException('Could not lock server CSV');
    }

    rewind($fp);
    $first = fgetcsv($fp);
    $maxId = 0;
    $exists = false;

    if ($first === false || (count($first) === 1 && trim((string)$first[0]) === '')) {
        ftruncate($fp, 0);
        rewind($fp);
        fputcsv($fp, $header);
    } else {
        $normalized = array_map(
            static fn($x) => strtolower(trim((string)$x)),
            $first
        );

        if ($normalized !== array_map('strtolower', $header)) {
            flock($fp, LOCK_UN);
            fclose($fp);
            throw new RuntimeException('Server CSV header is not the required nine-column format');
        }

        while (($row = fgetcsv($fp)) !== false) {
            if (isset($row[0]) && ctype_digit((string)$row[0])) {
                $maxId = max($maxId, (int)$row[0]);
            }

            if (count($row) >= 9 &&
                (string)$row[6] === $timestamp &&
                (string)$row[8] === $deviceId) {
                $exists = true;
            }
        }
    }

    $appended = false;
    $serverId = null;

    if (!$exists) {
        $serverId = $maxId + 1;
        fseek($fp, 0, SEEK_END);

        if (fputcsv($fp, [
            $serverId, $value1, $value2, $value3,
            $date, $time, $timestamp, $timezone, $deviceId
        ]) === false) {
            flock($fp, LOCK_UN);
            fclose($fp);
            throw new RuntimeException('Could not append server CSV');
        }

        fflush($fp);
        $appended = true;
    }

    flock($fp, LOCK_UN);
    fclose($fp);

    return ['csv_appended' => $appended, 'server_csv_id' => $serverId];
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        syncReply(405, ['ok'=>false, 'message'=>'POST requests only']);
    }

    $expected = trim((string)getenv('ESP_API_TOKEN'));
    $provided = trim((string)(
        $_SERVER['HTTP_X_API_TOKEN'] ?? $_POST['api_token'] ?? ''
    ));

    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        syncReply(401, ['ok'=>false, 'message'=>'Invalid API token']);
    }

    $csvId = trim((string)($_POST['csv_id'] ?? $_POST['id'] ?? ''));
    $value1 = trim((string)($_POST['value1'] ?? ''));
    $value2 = trim((string)($_POST['value2'] ?? ''));
    $value3 = trim((string)($_POST['value3'] ?? ''));
    $date = trim((string)($_POST['Date'] ?? ''));
    $time = trim((string)($_POST['Time'] ?? ''));
    $timestamp = trim((string)($_POST['TimeStamp'] ?? ''));
    $timezone = trim((string)($_POST['timezone'] ?? ''));
    $deviceId = trim((string)($_POST['device_id'] ?? ''));

    if ($csvId === '' || !ctype_digit($csvId)) {
        syncReply(400, ['ok'=>false, 'message'=>'Invalid CSV record ID']);
    }

    if ($value1 === '' || $value2 === '' || $value3 === '' ||
        !is_numeric($value1) || !is_numeric($value2) || !is_numeric($value3)) {
        syncReply(400, ['ok'=>false, 'message'=>'All three combined sensor values must be numeric']);
    }

    if (strlen($value1) > 30 || strlen($value2) > 30 ||
        strlen($value3) > 50 || strlen($timezone) > 64 ||
        strlen($deviceId) > 32) {
        syncReply(400, ['ok'=>false, 'message'=>'A field exceeds its database column length']);
    }

    // Exact combined ID written by ESP0001 firmware.
    if ($deviceId !== 'ESP0001,ESP0002,ESP0003') {
        syncReply(400, ['ok'=>false, 'message'=>'Unexpected combined device_id']);
    }

    $date = normalizeDate($date);

    if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {
        syncReply(400, ['ok'=>false, 'message'=>'Invalid Time format']);
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $timestamp)) {
        syncReply(400, ['ok'=>false, 'message'=>'Invalid TimeStamp format']);
    }

    try {
        new DateTimeZone($timezone);
    } catch (Throwable $e) {
        syncReply(400, ['ok'=>false, 'message'=>'Invalid timezone']);
    }

    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new RuntimeException('Database connection unavailable');
    }

    $conn->query("SET time_zone = '+00:00'");

    $stmt = $conn->prepare(
        "SELECT id FROM logs WHERE device_id = ? AND TimeStamp = ? LIMIT 1"
    );
    $stmt->bind_param('ss', $deviceId, $timestamp);
    $stmt->execute();
    $stmt->store_result();

    $alreadyInDb = ($stmt->num_rows > 0);
    $existingDbId = null;

    if ($alreadyInDb) {
        $stmt->bind_result($existingDbId);
        $stmt->fetch();
    }
    $stmt->close();

    $dbInserted = false;
    $dbId = $existingDbId;

    if (!$alreadyInDb) {
        $stmt = $conn->prepare(
            "INSERT INTO logs
             (value1,value2,value3,`Date`,`Time`,`TimeStamp`,timezone,device_id)
             VALUES (?,?,?,?,?,?,?,?)"
        );

        $stmt->bind_param(
            'ssssssss',
            $value1,$value2,$value3,$date,$time,$timestamp,$timezone,$deviceId
        );

        $stmt->execute();
        $dbInserted = true;
        $dbId = $conn->insert_id;
        $stmt->close();
    }

    $csvResult = appendServerCsv(
        __DIR__ . DIRECTORY_SEPARATOR . 'sensor_data.csv',
        $value1,$value2,$value3,$date,$time,$timestamp,$timezone,$deviceId
    );

    syncReply(200, [
        'ok'=>true,
        'message'=>'LittleFS historical record synchronized; duplicates skipped',
        'csv_id'=>$csvId,
        'device_id'=>$deviceId,
        'timestamp'=>$timestamp,
        'database_inserted'=>$dbInserted,
        'already_in_database'=>$alreadyInDb,
        'mysql_id'=>$dbId,
        'csv_appended'=>$csvResult['csv_appended'],
        'server_csv_id'=>$csvResult['server_csv_id']
    ]);

} catch (InvalidArgumentException $e) {
    syncReply(400, ['ok'=>false, 'message'=>$e->getMessage()]);
} catch (Throwable $e) {
    error_log('LittleFS CSV sync failed: '.$e->getMessage());
    syncReply(500, [
        'ok'=>false,
        'message'=>'Server could not process LittleFS historical record'
    ]);
}
