<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/config.php';
header_remove('X-Powered-By');

function rc_json(int $code,array $data): never {
    http_response_code($code); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data,JSON_UNESCAPED_SLASHES); exit;
}
function rc_token_ok(): bool {
    $expected=(string)(getenv('ESP_API_TOKEN') ?: '');
    $given=(string)($_SERVER['HTTP_X_API_TOKEN'] ?? $_POST['api_token'] ?? '');
    return $expected!=='' && $given!=='' && hash_equals($expected,$given);
}
function rc_h(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }

if (isset($_GET['action'])) {
    if (!rc_token_ok()) rc_json(401,['ok'=>false,'message'=>'Invalid API token']);
    if (!isset($conn) || !($conn instanceof mysqli)) rc_json(500,['ok'=>false,'message'=>'Database connection unavailable']);
    $action=(string)$_GET['action'];
    if ($action==='next' && $_SERVER['REQUEST_METHOD']==='GET') {
        $conn->query("CREATE TABLE IF NOT EXISTS remote_upload_commands (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          command VARCHAR(64) NOT NULL,
          status VARCHAR(20) NOT NULL DEFAULT 'pending',
          successful BIGINT NOT NULL DEFAULT 0,
          failed BIGINT NOT NULL DEFAULT 0,
          message VARCHAR(500) NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )");
        $conn->begin_transaction();
        try {
            $res=$conn->query("SELECT id,command FROM remote_upload_commands WHERE status='pending' ORDER BY id ASC LIMIT 1 FOR UPDATE");
            $row=$res?$res->fetch_assoc():null;
            if (!$row) { $conn->commit(); rc_json(200,['ok'=>true,'command'=>'NONE']); }
            $id=(int)$row['id'];
            $st=$conn->prepare("UPDATE remote_upload_commands SET status='running',message='Claimed by ESP0001' WHERE id=? AND status='pending'");
            $st->bind_param('i',$id); $st->execute(); $st->close();
            $conn->commit();
            rc_json(200,['ok'=>true,'command_id'=>(string)$id,'command'=>$row['command']]);
        } catch(Throwable $e) { $conn->rollback(); rc_json(500,['ok'=>false,'message'=>'Command claim failed']); }
    }
    if ($action==='result' && $_SERVER['REQUEST_METHOD']==='POST') {
        $id=(int)($_POST['command_id']??0);
        $status=(string)($_POST['status']??'failed');
        $success=max(0,(int)($_POST['successful']??0));
        $failed=max(0,(int)($_POST['failed']??0));
        $message=substr((string)($_POST['message']??''),0,500);
        if ($id<=0 || !in_array($status,['completed','failed'],true)) rc_json(400,['ok'=>false,'message'=>'Invalid result']);
        $st=$conn->prepare("UPDATE remote_upload_commands SET status=?,successful=?,failed=?,message=? WHERE id=? AND status='running'");
        $st->bind_param('siisi',$status,$success,$failed,$message,$id);
        $st->execute(); $changed=$st->affected_rows; $st->close();
        if ($changed<0) rc_json(500,['ok'=>false,'message'=>'Could not save command result']);
        rc_json(200,['ok'=>true,'updated'=>true]);
    }
    rc_json(400,['ok'=>false,'message'=>'Unknown action']);
}

// Browser control page. Login key is stored in Render as REMOTE_COMMAND_KEY.
$key=(string)(getenv('REMOTE_COMMAND_KEY') ?: '');
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['login_key'])) {
    if ($key!=='' && hash_equals($key,(string)$_POST['login_key'])) $_SESSION['rc_logged_in']=true;
}
if (isset($_GET['logout'])) { unset($_SESSION['rc_logged_in']); header('Location: remote_control.php'); exit; }
$logged=!empty($_SESSION['rc_logged_in']);
$message='';
if ($logged && $_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['queue_command'])) {
    $allowed=['UPLOAD_LITTLEFS','UPLOAD_SD_CARD','DOWNLOAD_TO_LITTLEFS','DOWNLOAD_TO_SD_CARD'];
    $cmd=(string)$_POST['queue_command'];
    if (in_array($cmd,$allowed,true)) {
        $conn->query("CREATE TABLE IF NOT EXISTS remote_upload_commands (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          command VARCHAR(64) NOT NULL,
          status VARCHAR(20) NOT NULL DEFAULT 'pending',
          successful BIGINT NOT NULL DEFAULT 0,
          failed BIGINT NOT NULL DEFAULT 0,
          message VARCHAR(500) NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )");
        $st=$conn->prepare("INSERT INTO remote_upload_commands(command,status,message) VALUES(?,'pending','Queued from website')");
        $st->bind_param('s',$cmd); $st->execute(); $id=$conn->insert_id; $st->close();
        $message="Command #".$id." queued: ".$cmd;
    }
}
$rows=[];
if ($logged && isset($conn) && $conn instanceof mysqli) {
    $res=$conn->query("SELECT id,command,status,successful,failed,message,created_at,updated_at FROM remote_upload_commands ORDER BY id DESC LIMIT 20");
    if ($res) while($r=$res->fetch_assoc()) $rows[]=$r;
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>DATALOGGER11 Remote Sync Control</title>
<style>
body{font-family:Arial,sans-serif;background:#f3f6fa;margin:0;color:#172033}.wrap{max-width:980px;margin:25px auto;padding:16px}.panel{background:#fff;border:1px solid #d8e0ea;border-radius:10px;padding:20px;margin-bottom:18px}h1{color:#174a78}button{padding:12px 16px;margin:5px;border:0;border-radius:6px;background:#1769aa;color:white;font-weight:bold;cursor:pointer}button.download{background:#16804a}.msg{padding:12px;background:#e7f5eb;border-radius:6px;margin:12px 0}table{width:100%;border-collapse:collapse;font-size:13px}th,td{padding:9px;border:1px solid #d9e1e9;text-align:left}th{background:#e7eef6}.muted{color:#667085;font-size:13px}.login{max-width:420px}input{padding:11px;width:95%;margin:8px 0;border:1px solid #bbc6d2;border-radius:5px}
</style></head><body><div class="wrap"><h1>DATALOGGER11 – Remote Upload / Download Control</h1>
<?php if(!$logged): ?><div class="panel login"><h2>Administrator Login</h2><form method="post"><label>Remote command key</label><input type="password" name="login_key" required><button type="submit">Login</button></form><p class="muted">Set REMOTE_COMMAND_KEY in Render environment variables.</p></div>
<?php else: ?>
<div class="panel"><p>ESP0001 master controls both local storage devices. MERGE mode only adds missing records; it does not delete local or Render records.</p>
<?php if($message!==''): ?><div class="msg"><?=rc_h($message)?></div><?php endif;?>
<form method="post">
<button name="queue_command" value="UPLOAD_LITTLEFS">UPLOAD LITTLEFS</button>
<button name="queue_command" value="UPLOAD_SD_CARD">UPLOAD SD CARD</button>
<button class="download" name="queue_command" value="DOWNLOAD_TO_LITTLEFS">DOWNLOAD TO LITTLEFS</button>
<button class="download" name="queue_command" value="DOWNLOAD_TO_SD_CARD">DOWNLOAD TO SD CARD</button>
</form><p class="muted">Downloads read Render logs in ascending database-ID batches. Local duplicates are skipped using TimeStamp + device_id.</p><a href="?logout=1">Logout</a></div>
<div class="panel"><h2>Recent commands</h2><table><thead><tr><th>ID</th><th>Command</th><th>Status</th><th>Added</th><th>Skipped/Failed</th><th>Message</th><th>Updated</th></tr></thead><tbody>
<?php foreach($rows as $r): ?><tr><td><?=rc_h((string)$r['id'])?></td><td><?=rc_h($r['command'])?></td><td><?=rc_h($r['status'])?></td><td><?=rc_h((string)$r['successful'])?></td><td><?=rc_h((string)$r['failed'])?></td><td><?=rc_h((string)$r['message'])?></td><td><?=rc_h((string)$r['updated_at'])?></td></tr><?php endforeach;?>
<?php if(!$rows): ?><tr><td colspan="7">No commands yet.</td></tr><?php endif;?></tbody></table></div>
<script>setTimeout(()=>location.reload(),15000);</script>
<?php endif;?></div></body></html>
