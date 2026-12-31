<?php
/*
 * DATALOGGER11 REMOTE - Home Page
 * Read-only dashboard for ESP0001, ESP0002 and ESP0003.
 * Uses the same Render/TiDB connection as the project's config.php.
 */

declare(strict_types=1);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

require_once __DIR__ . '/config.php';

function page_h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$dbOk = false;
$errorMessage = '';
$totalLogs = 0;
$totalCycles = 0;
$completedCycles = 0;
$incompleteCycles = 0;
$pendingReadings = 0;
$recentLogs = [];
$recentCycles = [];

try {
    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new RuntimeException('Database connection is not available.');
    }

    $totalLogs = (int)$conn->query('SELECT COUNT(*) AS n FROM logs')->fetch_assoc()['n'];
    $totalCycles = (int)$conn->query('SELECT COUNT(*) AS n FROM sensor_cycles')->fetch_assoc()['n'];
    $completedCycles = (int)$conn->query('SELECT COUNT(*) AS n FROM sensor_cycles WHERE completed = 1')->fetch_assoc()['n'];
    $incompleteCycles = (int)$conn->query('SELECT COUNT(*) AS n FROM sensor_cycles WHERE completed = 0')->fetch_assoc()['n'];
    $pendingReadings = (int)$conn->query('SELECT COUNT(*) AS n FROM sensor_pending')->fetch_assoc()['n'];

    $result = $conn->query("SELECT id, value1, value2, value3, Date, Time, TimeStamp, timezone, device_id
                            FROM logs ORDER BY id DESC LIMIT 10");
    while ($row = $result->fetch_assoc()) {
        $recentLogs[] = $row;
    }

    $result = $conn->query("SELECT c.cycle_id, c.completed, c.created_at,
                                   COUNT(p.device_id) AS readings_received
                            FROM sensor_cycles c
                            LEFT JOIN sensor_pending p ON p.cycle_id = c.cycle_id
                            GROUP BY c.cycle_id, c.completed, c.created_at
                            ORDER BY c.created_at DESC LIMIT 10");
    while ($row = $result->fetch_assoc()) {
        $recentCycles[] = $row;
    }

    $dbOk = true;
} catch (Throwable $e) {
    error_log('DATALOGGER11 home page error: ' . $e->getMessage());
    $errorMessage = 'The database could not be read. Please check the Render environment variables, database tables, and application logs.';
}

$indiaTime = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="30">
<title>DATALOGGER11 REMOTE - Home</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f6fb;color:#172033;font-family:Arial,Helvetica,sans-serif}
header{background:#12345a;color:#fff;padding:25px 18px;text-align:center}header h1{margin:0 0 8px;font-size:27px}header p{margin:0;color:#dbeafe}
main{max-width:1100px;margin:22px auto;padding:0 14px}.status{padding:13px 16px;border-radius:9px;margin-bottom:17px;background:#fff;border-left:5px solid #999}
.status.ok{border-color:#15945b}.status.bad{border-color:#c0392b}.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:13px;margin-bottom:22px}
.card{background:#fff;border-radius:10px;padding:18px;box-shadow:0 2px 8px #15294b12}.card .number{font-size:29px;font-weight:bold;margin-top:9px;color:#12345a}.card .name{font-size:14px;color:#58657a}
.section{background:#fff;border-radius:10px;padding:17px;margin:17px 0;box-shadow:0 2px 8px #15294b12;overflow:hidden}h2{font-size:19px;margin:0 0 13px;color:#12345a}
.table-wrap{overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:13px;min-width:650px}th,td{padding:10px 9px;border-bottom:1px solid #e7ebf1;text-align:left;white-space:nowrap}th{background:#edf3fa;color:#243b59}
.pill{display:inline-block;padding:4px 9px;border-radius:20px;font-size:12px;background:#e8f7ef;color:#12643d}.wait{background:#fff4df;color:#875600}.links{display:flex;gap:12px;flex-wrap:wrap;margin:18px 0}.links a{display:inline-block;background:#12345a;color:white;text-decoration:none;padding:11px 15px;border-radius:7px}.links a:hover{background:#205184}.muted{color:#68758a;font-size:12px}footer{text-align:center;padding:20px;color:#68758a;font-size:12px}
@media(max-width:500px){header h1{font-size:22px}.section{padding:13px}}
</style>
</head>
<body>
<header>
  <h1>DATALOGGER11 REMOTE</h1>
  <p>Three-controller sensor monitoring dashboard</p>
</header>
<main>
  <div class="status <?php echo $dbOk ? 'ok' : 'bad'; ?>">
    <strong><?php echo $dbOk ? 'Database connection: WORKING' : 'Database connection: CHECK REQUIRED'; ?></strong>
    <span class="muted"> | India time: <?php echo page_h($indiaTime->format('d-m-Y H:i:s')); ?> | Page refreshes every 30 seconds</span>
    <?php if (!$dbOk): ?><p><?php echo page_h($errorMessage); ?></p><?php endif; ?>
  </div>

  <div class="cards">
    <div class="card"><div class="name">Total combined log records</div><div class="number"><?php echo $dbOk ? number_format($totalLogs) : '—'; ?></div></div>
    <div class="card"><div class="name">Total cycles</div><div class="number"><?php echo $dbOk ? number_format($totalCycles) : '—'; ?></div></div>
    <div class="card"><div class="name">Completed cycles</div><div class="number"><?php echo $dbOk ? number_format($completedCycles) : '—'; ?></div></div>
    <div class="card"><div class="name">Incomplete cycles</div><div class="number"><?php echo $dbOk ? number_format($incompleteCycles) : '—'; ?></div></div>
    <div class="card"><div class="name">Pending controller readings</div><div class="number"><?php echo $dbOk ? number_format($pendingReadings) : '—'; ?></div></div>
  </div>

  <div class="section">
    <h2>Controller arrangement</h2>
    <p><strong>ESP0001</strong> — Master: starts cycles and stores the completed combined record locally.</p>
    <p><strong>ESP0002</strong> — Slave: submits its sensor reading.</p>
    <p><strong>ESP0003</strong> — Slave: submits its sensor reading.</p>
  </div>

  <?php if ($dbOk): ?>
  <div class="section">
    <h2>Latest combined records in logs</h2>
    <div class="table-wrap"><table>
      <thead><tr><th>ID</th><th>Value 1</th><th>Value 2</th><th>Value 3</th><th>Date</th><th>Time</th><th>Device ID</th></tr></thead>
      <tbody>
      <?php if (!$recentLogs): ?><tr><td colspan="7">No combined records found in logs.</td></tr><?php endif; ?>
      <?php foreach ($recentLogs as $r): ?><tr>
        <td><?php echo page_h($r['id']); ?></td><td><?php echo page_h($r['value1']); ?></td><td><?php echo page_h($r['value2']); ?></td><td><?php echo page_h($r['value3']); ?></td>
        <td><?php echo page_h($r['Date']); ?></td><td><?php echo page_h($r['Time']); ?></td><td><?php echo page_h($r['device_id']); ?></td>
      </tr><?php endforeach; ?>
      </tbody>
    </table></div>
  </div>

  <div class="section">
    <h2>Recent sensor cycles</h2>
    <div class="table-wrap"><table>
      <thead><tr><th>Cycle ID</th><th>Status</th><th>Readings received</th><th>Created at (database time)</th></tr></thead>
      <tbody>
      <?php if (!$recentCycles): ?><tr><td colspan="4">No cycles found.</td></tr><?php endif; ?>
      <?php foreach ($recentCycles as $r): $done = ((int)$r['completed'] === 1); ?>
        <tr><td><?php echo page_h($r['cycle_id']); ?></td><td><span class="pill <?php echo $done ? '' : 'wait'; ?>"><?php echo $done ? 'Completed' : 'Not completed'; ?></span></td>
        <td><?php echo page_h($r['readings_received']); ?> / 3</td><td><?php echo page_h($r['created_at']); ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
  <?php endif; ?>

  <div class="links">
    <a href="status.php" target="_blank" rel="noopener">Open JSON Status</a>
  </div>
  <p class="muted">This home page is read-only. It does not start cycles, change sensor data, or modify database records.</p>
</main>
<footer>DATALOGGER11 REMOTE</footer>
</body>
</html>
