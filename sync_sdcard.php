<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(int $code, array $data): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}
function token_ok(): bool {
    $expected = (string)(getenv('ESP_API_TOKEN') ?: '');
    $given = (string)($_SERVER['HTTP_X_API_TOKEN'] ?? $_POST['api_token'] ?? '');
    return $expected !== '' && $given !== '' && hash_equals($expected, $given);
}
function valid_date(string $s): bool {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1 ||
           preg_match('/^\d{2}-\d{2}-\d{4}$/', $s) === 1;
}
function normalize_date(string $s): string {
    if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $s, $m)) {
        return $m[3] . '-' . $m[2] . '-' . $m[1];
    }
    return $s;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(405, ['ok'=>false,'message'=>'POST requests only']);
if (!token_ok()) reply(401, ['ok'=>false,'message'=>'Invalid API token']);

$csvId = trim((string)($_POST['csv_id'] ?? $_POST['id'] ?? ''));
$v1 = trim((string)($_POST['value1'] ?? ''));
$v2 = trim((string)($_POST['value2'] ?? ''));
$v3 = trim((string)($_POST['value3'] ?? ''));
$date = trim((string)($_POST['Date'] ?? $_POST['date'] ?? ''));
$time = trim((string)($_POST['Time'] ?? $_POST['time'] ?? ''));
$timestamp = trim((string)($_POST['TimeStamp'] ?? $_POST['timestamp'] ?? ''));
$timezone = trim((string)($_POST['timezone'] ?? ''));
$deviceId = trim((string)($_POST['device_id'] ?? ''));

if ($csvId === '' || !is_numeric($v1) || !is_numeric($v2) || !is_numeric($v3) ||
    !valid_date($date) || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $time) ||
    $timestamp === '' || $timezone === '' ||
    $deviceId !== 'ESP0001,ESP0002,ESP0003') {
    reply(400, ['ok'=>false,'message'=>'Invalid or incomplete combined CSV row']);
}
$date = normalize_date($date);
if (!isset($conn) || !($conn instanceof mysqli)) reply(500, ['ok'=>false,'message'=>'Database connection unavailable']);

$inserted = false;
$already = false;
$mysqlId = null;
try {
    $check = $conn->prepare('SELECT id FROM logs WHERE TimeStamp=? AND device_id=? LIMIT 1');
    if (!$check) throw new RuntimeException($conn->error);
    $check->bind_param('ss', $timestamp, $deviceId);
    $check->execute();
    $existing = $check->get_result()->fetch_assoc();
    $check->close();

    if ($existing) {
        $already = true;
        $mysqlId = (int)$existing['id'];
    } else {
        $stmt = $conn->prepare('INSERT INTO logs (value1,value2,value3,Date,Time,TimeStamp,timezone,device_id) VALUES (?,?,?,?,?,?,?,?)');
        if (!$stmt) throw new RuntimeException($conn->error);
        $stmt->bind_param('ssssssss', $v1, $v2, $v3, $date, $time, $timestamp, $timezone, $deviceId);
        if (!$stmt->execute()) throw new RuntimeException($stmt->error);
        $inserted = true;
        $mysqlId = (int)$conn->insert_id;
        $stmt->close();
    }

    // Preserve the existing server CSV as a secondary archive; append only if absent.
    $csvPath = __DIR__ . '/sensor_data.csv';
    $header = 'id,value1,value2,value3,Date,Time,TimeStamp,timezone,device_id';
    $csvExists = false;
    if (is_file($csvPath)) {
        $fh = fopen($csvPath, 'r');
        if ($fh) {
            fgetcsv($fh);
            while (($r = fgetcsv($fh)) !== false) {
                if (count($r) >= 9 && (string)$r[6] === $timestamp && (string)$r[8] === $deviceId) {
                    $csvExists = true; break;
                }
            }
            fclose($fh);
        }
    }
    $csvAppended = false;
    if (!$csvExists) {
        $newFile = !is_file($csvPath) || filesize($csvPath) === 0;
        $fh = fopen($csvPath, 'a');
        if (!$fh) throw new RuntimeException('Cannot append server CSV');
        if ($newFile) fputcsv($fh, explode(',', $header));
        fputcsv($fh, [$csvId,$v1,$v2,$v3,$date,$time,$timestamp,$timezone,$deviceId]);
        fclose($fh);
        $csvAppended = true;
    }

    reply(200, [
        'ok'=>true, 'database_inserted'=>$inserted, 'already_in_database'=>$already,
        'mysql_id'=>$mysqlId, 'csv_appended'=>$csvAppended,
        'message'=>$inserted ? 'Inserted into logs' : 'Duplicate already exists; skipped'
    ]);
} catch (Throwable $e) {
    reply(500, ['ok'=>false,'message'=>'Upload failed: '.$e->getMessage()]);
}
