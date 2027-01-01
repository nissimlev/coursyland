<?php
// הצגת מכירות של לקוח (או כולם) לתקופה כלשהי — תצוגה בלבד, לא נשמר דוח
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/reports.php';

startSession();
requireLogin();

$db = getDB();

$validDate = fn($d) => is_string($d) && ($t = DateTime::createFromFormat('!Y-m-d', $d)) && $t->format('Y-m-d') === $d;

// טווחים מוכנים
$y = (int)date('Y');
$q = currentQuarter();
$lq = lastEndedQuarter();
$thisQ = quarterDates($q['year'], $q['quarter']);
$lastQ = quarterDates($lq['year'], $lq['quarter']);
$presets = [
    'החודש'        => [date('Y-m-01'), date('Y-m-t')],
    'החודש הקודם'  => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    'הרבעון'       => [$thisQ['start'], $thisQ['end']],
    'הרבעון הקודם' => [$lastQ['start'], $lastQ['end']],
    'השנה'         => ["$y-01-01", "$y-12-31"],
    'השנה הקודמת'  => [($y - 1) . '-01-01', ($y - 1) . '-12-31'],
    'הכל'          => ['2020-01-01', date('Y-m-d')],
];

$clientId = (int)($_GET['client_id'] ?? 0);
$from = $validDate($_GET['date_from'] ?? null) ? $_GET['date_from'] : $lastQ['start'];
$to   = $validDate($_GET['date_to'] ?? null)   ? $_GET['date_to']   : date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];

$clients = $db->query("SELECT * FROM clients ORDER BY name")->fetchAll();
$client  = null;
foreach ($clients as $c) if ((int)$c['id'] === $clientId) $client = $c;

$rows = [];
foreach ($client ? [$client] : $clients as $c) {
    $rows[] = ['client' => $c] + clientSalesSummary($db, $c, $from, $to);
}
$sum = fn(string $k) => array_sum(array_column($rows, $k));

// אפשר לשמור כדוח רק כשהטווח הוא בדיוק רבעון
$asQuarter = null;
if ($client) {
    $qy = (int)substr($from, 0, 4);
    for ($i = 1; $i <= 4; $i++) {
        $d = quarterDates($qy, $i);
        if ($d['start'] === $from && $d['end'] === $to) $asQuarter = [$qy, $i];
    }
}
$url = fn(array $r) => '?' . http_build_query(['client_id' => $clientId ?: '', 'date_from' => $r[0], 'date_to' => $r[1]]);
?>
<!DOCTYPE html>
<html lang="he" dir="rtl">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>סיכום מכירות — CoursyLand Admin</title>
  <link rel="stylesheet" href="/dashboard/assets/style.css">
</head>
<body data-autosync>
<div class="layout">
  <?php require_once __DIR__ . '/../includes/layout.php'; renderSidebar('sales'); ?>
  <div class="main-content">
    <div class="topbar">
      <h2>סיכום מכירות<?= $client ? ': ' . escape($client['name']) : ' לפי לקוח' ?></h2>
      <div class="topbar-actions">
        <?= syncStatusHtml($db) ?>
        <a href="dashboard.php" class="btn btn-ghost btn-sm">← כל המכירות</a>
      </div>
    </div>
    <div class="page-body">
      <div class="card">
        <form method="GET" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;">
          <div class="form-group" style="margin:0;min-width:180px;">
            <label>לקוח</label>
            <select name="client_id" class="form-control" onchange="this.form.submit()">
              <option value="">כל הלקוחות</option>
              <?php foreach ($clients as $c): ?>
                <option value="<?= $c['id'] ?>" <?= (int)$c['id'] === $clientId ? 'selected' : '' ?>><?= escape($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label>מתאריך</label>
            <input type="date" name="date_from" value="<?= $from ?>" class="form-control">
          </div>
          <div class="form-group" style="margin:0;">
            <label>עד תאריך</label>
            <input type="date" name="date_to" value="<?= $to ?>" class="form-control">
          </div>
          <button type="submit" class="btn btn-primary btn-sm">הצג</button>
        </form>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;">
          <?php foreach ($presets as $label => $r): ?>
            <a href="<?= escape($url($r)) ?>" class="btn btn-sm <?= $r === [$from, $to] ? 'btn-primary' : 'btn-ghost' ?>"><?= $label ?></a>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="stats-grid">
        <div class="stat-card"><span class="label">מכירות</span><span class="value"><?= formatMoney((float)$sum('total')) ?></span><span class="sub"><?= $sum('count') ?> עסקאות</span></div>
        <div class="stat-card purple"><span class="label">עמלת CoursyLand<?= $client ? " ({$rows[0]['rate']}%)" : '' ?></span><span class="value"><?= formatMoney((float)$sum('commission')) ?></span></div>
        <div class="stat-card"><span class="label"><?= $client ? 'לתשלום ללקוח' : 'לתשלום לבעלי קורסים' ?></span><span class="value"><?= formatMoney((float)$sum('net')) ?></span></div>
      </div>

      <?php if (!$client): ?>
        <div class="card">
          <div class="card-header"><h3>לפי לקוח</h3></div>
          <div class="table-wrap"><table>
            <thead><tr><th>לקוח</th><th>עסקאות</th><th>מכירות</th><th>עמלה</th><th>לתשלום</th></tr></thead>
            <tbody>
              <?php foreach ($rows as $r): ?>
                <tr>
                  <td><a href="<?= escape('?' . http_build_query(['client_id' => $r['client']['id'], 'date_from' => $from, 'date_to' => $to])) ?>"><?= escape($r['client']['name']) ?></a></td>
                  <td><?= $r['count'] ?></td>
                  <td><?= formatMoney($r['total']) ?></td>
                  <td><?= formatMoney($r['commission']) ?> <span class="text-muted text-small">(<?= $r['rate'] ?>%)</span></td>
                  <td><strong><?= formatMoney($r['net']) ?></strong></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
      <?php elseif (!$rows[0]['count']): ?>
        <div class="card"><div class="empty-state"><p>אין מכירות ללקוח הזה בתקופה שנבחרה.</p></div></div>
      <?php else: ?>
        <div class="card">
          <div class="card-header"><h3>לפי קורס</h3></div>
          <div class="table-wrap"><table>
            <thead><tr><th>קורס</th><th>עסקאות</th><th>מכירות</th></tr></thead>
            <tbody>
              <?php foreach ($rows[0]['breakdown'] as $b): ?>
                <tr><td><?= escape($b['course_name']) ?></td><td><?= $b['count'] ?></td><td><?= formatMoney((float)$b['total']) ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
        <div class="card">
          <div class="card-header"><h3>פירוט רכישות</h3></div>
          <div class="table-wrap"><table>
            <thead><tr><th>תאריך</th><th>שם קונה</th><th>קורס</th><th>סכום</th></tr></thead>
            <tbody>
              <?php foreach ($rows[0]['purchases'] as $p): ?>
                <tr><td><?= formatDate($p['purchase_date']) ?></td><td><?= escape($p['buyer_name'] ?: '—') ?></td><td><?= escape($p['course_name']) ?></td><td><?= formatMoney((float)$p['amount']) ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
      <?php endif; ?>

      <div style="display:flex;gap:12px;align-items:center;">
        <span class="text-muted text-small">תצוגה בלבד. שום דבר לא נשמר.</span>
        <?php if ($asQuarter): ?>
          <form method="POST" action="/dashboard/reports/generate.php">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="client_id" value="<?= $clientId ?>">
            <input type="hidden" name="year" value="<?= $asQuarter[0] ?>">
            <input type="hidden" name="quarter_number" value="<?= $asQuarter[1] ?>">
            <button type="submit" class="btn btn-outline btn-sm">שמור כדוח רבעוני</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<div class="toast-container"></div>
<script src="/dashboard/assets/script.js?v=2"></script>
</body>
</html>
