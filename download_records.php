<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function out(int $code, array $data): never {
    http_response_code($code); echo json_encode($data, JSON_UNESCAPED_SLASHES); exit;
}
$expected = (string)(getenv('ESP_API_TOKEN') ?: '');
$given = (string)($_SERVER['HTTP_X_API_TOKEN'] ?? $_GET['api_token'] ?? '');
if ($expected === '' || $given === '' || !hash_equals($expected,$given)) out(401,['ok'=>false,'message'=>'Invalid API token']);
if ($_SERVER['REQUEST_METHOD'] !== 'GET') out(405,['ok'=>false,'message'=>'GET requests only']);
if (!isset($conn) || !($conn instanceof mysqli)) out(500,['ok'=>false,'message'=>'Database connection unavailable']);
$after = filter_input(INPUT_GET,'after_id',FILTER_VALIDATE_INT);
$limit = filter_input(INPUT_GET,'limit',FILTER_VALIDATE_INT);
$after = ($after === false || $after === null || $after < 0) ? 0 : $after;
$limit = ($limit === false || $limit === null) ? 10 : max(1,min(20,$limit));
try {
    $stmt = $conn->prepare('SELECT id,value1,value2,value3,Date,Time,TimeStamp,timezone,device_id FROM logs WHERE id > ? ORDER BY id ASC LIMIT ?');
    if (!$stmt) throw new RuntimeException($conn->error);
    $stmt->bind_param('ii',$after,$limit);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows=[]; $next=$after;
    while ($r=$res->fetch_assoc()) {
        $rows[]=[
            'id'=>(string)$r['id'],
            'value1'=>(string)$r['value1'],
            'value2'=>(string)$r['value2'],
            'value3'=>(string)$r['value3'],
            'Date'=>(string)$r['Date'],
            'Time'=>(string)$r['Time'],
            'TimeStamp'=>(string)$r['TimeStamp'],
            'timezone'=>(string)$r['timezone'],
            'device_id'=>(string)$r['device_id']
        ];
        $next=(int)$r['id'];
    }
    $stmt->close();
    out(200,['ok'=>true,'records'=>$rows,'next_after_id'=>$next,'has_more'=>count($rows)===$limit,'batch_count'=>count($rows)]);
} catch(Throwable $e) {
    out(500,['ok'=>false,'message'=>'Download query failed: '.$e->getMessage()]);
}
