<?php
/*
 * DATALOGGER9_REMOTE - single-file remote upload control
 * Upload this file beside config.php and the existing sync endpoints.
 */
declare(strict_types=1);
session_start();
require_once __DIR__ . '/config.php';

header_remove('X-Powered-By');

function rc_json(int $code, array $data): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}
function rc_token_ok(): bool {
    $expected = trim((string)getenv('ESP_API_TOKEN'));
    $given = trim((string)($_SERVER['HTTP_X_API_TOKEN'] ?? ''));
    return $expected !== '' && $given !== '' && hash_equals($expected, $given);
}
function rc_table(mysqli $db): void {
    $db->query("CREATE TABLE IF NOT EXISTS remote_upload_commands (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      command VARCHAR(32) NOT NULL,
      status VARCHAR(20) NOT NULL DEFAULT 'pending',
      successful INT NOT NULL DEFAULT 0,
      failed INT NOT NULL DEFAULT 0,
      message VARCHAR(500) NOT NULL DEFAULT '',
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      INDEX idx_status_id (status,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function rc_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

try { rc_table($conn); } catch (Throwable $e) {
    error_log('remote_control table error: '.$e->getMessage());
    http_response_code(500); exit('Database error. Check Render logs and database settings.');
}

/* ESP8266 API: poll and claim one pending command */
if (($_GET['action'] ?? '') === 'next') {
    if (!rc_token_ok()) rc_json(401, ['ok'=>false,'message'=>'Invalid API token']);
    $conn->begin_transaction();
    try {
        $res = $conn->query("SELECT id, command FROM remote_upload_commands WHERE status='pending' ORDER BY id ASC LIMIT 1 FOR UPDATE");
        $row = $res->fetch_assoc();
        if (!$row) {
            $conn->commit();
            rc_json(200, ['ok'=>true,'command'=>'NONE']);
        }
        $id = (int)$row['id'];
        $stmt = $conn->prepare("UPDATE remote_upload_commands SET status='running', message='Claimed by ESP0001' WHERE id=? AND status='pending'");
        $stmt->bind_param('i', $id); $stmt->execute(); $stmt->close();
        $conn->commit();
        rc_json(200, ['ok'=>true,'command_id'=>(string)$id,'command'=>$row['command']]);
    } catch (Throwable $e) {
        $conn->rollback(); error_log('remote_control poll error: '.$e->getMessage());
        rc_json(500, ['ok'=>false,'message'=>'Could not claim command']);
    }
}

/* ESP8266 API: report result */
if (($_GET['action'] ?? '') === 'result') {
    if (!rc_token_ok()) rc_json(401, ['ok'=>false,'message'=>'Invalid API token']);
    $id = filter_var($_POST['command_id'] ?? null, FILTER_VALIDATE_INT);
    $status = (string)($_POST['status'] ?? '');
    $success = max(0, (int)($_POST['successful'] ?? 0));
    $failed = max(0, (int)($_POST['failed'] ?? 0));
    $message = substr(trim((string)($_POST['message'] ?? '')), 0, 500);
    if (!$id || !in_array($status, ['completed','failed'], true)) {
        rc_json(400, ['ok'=>false,'message'=>'Invalid result fields']);
    }
    $stmt = $conn->prepare("UPDATE remote_upload_commands SET status=?, successful=?, failed=?, message=? WHERE id=?");
    $stmt->bind_param('siisi', $status, $success, $failed, $message, $id);
    $stmt->execute(); $changed = $stmt->affected_rows; $stmt->close();
    rc_json(200, ['ok'=>true,'updated'=>($changed >= 0)]);
}

/* Browser login and command submission */
$key = trim((string)getenv('REMOTE_COMMAND_KEY'));
if ($key === '') { http_response_code(500); exit('Set REMOTE_COMMAND_KEY in Render Environment first.'); }
if (isset($_POST['logout'])) { session_destroy(); header('Location: '.$_SERVER['PHP_SELF']); exit; }
$error = '';
if (isset($_POST['login'])) {
    if (hash_equals($key, (string)($_POST['access_key'] ?? ''))) {
        session_regenerate_id(true); $_SESSION['rc_auth'] = true; $_SESSION['rc_csrf'] = bin2hex(random_bytes(24));
        header('Location: '.$_SERVER['PHP_SELF']); exit;
    }
    $error = 'Incorrect access key.';
}
if (!empty($_SESSION['rc_auth']) && isset($_POST['command'])) {
    if (!hash_equals((string)($_SESSION['rc_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        $error = 'Security check failed. Refresh the page and try again.';
    } else {
        $command = (string)$_POST['command'];
        if (in_array($command, ['UPLOAD_LITTLEFS','UPLOAD_SD_CARD'], true)) {
            $stmt = $conn->prepare("INSERT INTO remote_upload_commands (command,status,message) VALUES (?,'pending','Waiting for ESP0001')");
            $stmt->bind_param('s', $command); $stmt->execute(); $newId = $conn->insert_id; $stmt->close();
            $_SESSION['rc_notice'] = "Command #".$newId." queued. ESP0001 will collect it when idle.";
            header('Location: '.$_SERVER['PHP_SELF']); exit;
        }
        $error = 'Unknown command.';
    }
}
$notice = (string)($_SESSION['rc_notice'] ?? ''); unset($_SESSION['rc_notice']);
$loggedIn = !empty($_SESSION['rc_auth']);
$rows = [];
if ($loggedIn) {
    $_SESSION['rc_csrf'] = $_SESSION['rc_csrf'] ?? bin2hex(random_bytes(24));
    $res = $conn->query("SELECT id,command,status,successful,failed,message,created_at,updated_at FROM remote_upload_commands ORDER BY id DESC LIMIT 15");
    while ($r = $res->fetch_assoc()) $rows[] = $r;
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>DATALOGGER9 Remote Control</title>
<style>
body{font:16px Arial,sans-serif;background:#f3f5f8;margin:0;padding:20px;color:#172033}.wrap{max-width:850px;margin:auto;background:white;padding:22px;border-radius:12px;box-shadow:0 2px 12px #0001}h2{margin-top:0}button{padding:13px 18px;margin:6px 8px 6px 0;border:0;border-radius:7px;background:#1769aa;color:white;font-weight:bold;cursor:pointer}button.sd{background:#287747}input{padding:12px;width:min(90%,360px);margin:8px 0}table{width:100%;border-collapse:collapse;margin-top:16px;font-size:14px}th,td{padding:9px;border-bottom:1px solid #ddd;text-align:left}th{background:#edf2f7}.msg{padding:10px;background:#e8f5e9;border-radius:6px}.err{color:#b00020}.muted{color:#596579;font-size:14px}
</style></head><body><main class="wrap">
<h2>DATALOGGER9 – Remote Upload Control</h2>
<p class="muted">Commands are executed by ESP0001 (master). Keep ESP0001 powered and connected to Wi-Fi.</p>
<?php if (!$loggedIn): ?>
<?php if ($error) echo '<p class="err">'.rc_h($error).'</p>'; ?>
<form method="post"><label>Remote command access key</label><br><input type="password" name="access_key" required autocomplete="current-password"><br><button name="login" value="1">Login</button></form>
<?php else: ?>
<?php if ($notice) echo '<p class="msg">'.rc_h($notice).'</p>'; ?>
<?php if ($error) echo '<p class="err">'.rc_h($error).'</p>'; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=rc_h((string)$_SESSION['rc_csrf'])?>">
<button name="command" value="UPLOAD_LITTLEFS" onclick="return confirm('Start uploading LittleFS CSV records?')">UPLOAD LITTLEFS</button>
<button class="sd" name="command" value="UPLOAD_SD_CARD" onclick="return confirm('Start uploading SD-card CSV records?')">UPLOAD SD CARD</button></form>
<h3>Recent commands</h3><table><tr><th>ID</th><th>Command</th><th>Status</th><th>Success</th><th>Failed</th><th>Message</th><th>Updated</th></tr>
<?php foreach($rows as $r): ?><tr><td><?=rc_h((string)$r['id'])?></td><td><?=rc_h($r['command'])?></td><td><?=rc_h($r['status'])?></td><td><?=rc_h((string)$r['successful'])?></td><td><?=rc_h((string)$r['failed'])?></td><td><?=rc_h($r['message'])?></td><td><?=rc_h($r['updated_at'])?></td></tr><?php endforeach; ?>
</table><form method="post" style="margin-top:16px"><button name="logout" value="1">Logout</button></form>
<p class="muted">This page refreshes every 15 seconds to show updated upload results.</p><script>setTimeout(()=>location.reload(),15000)</script>
<?php endif; ?></main></body></html>
