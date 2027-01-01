<?php
/**
 * מסך המכירות של הלקוח. משמש את /portal/ ואת "צפה כלקוח" בדשבורד, כדי ששניהם
 * יהיו תמיד אותו מסך. כל השאילתות מסוננות לפי $client['id'], שמגיע מהסשן
 * (או ממנהל מחובר) ולעולם לא מהכתובת באזור הלקוח.
 */
require_once __DIR__ . '/reports.php';

/** התקופה שנבחרה. בלי בחירה: החודש האחרון שיש בו מכירות. */
function portalPeriod(PDO $db, int $clientId, array $get): array {
    $months = ['','ינואר','פברואר','מרץ','אפריל','מאי','יוני','יולי','אוגוסט','ספטמבר','אוקטובר','נובמבר','דצמבר'];
    $num  = fn(string $k, int $min, int $max, int $def) => is_numeric($get[$k] ?? null) ? min($max, max($min, (int)$get[$k])) : $def;
    $mode = in_array($get['filter'] ?? '', ['month', 'quarter', 'year'], true) ? $get['filter'] : 'month';
    $year = $num('year', 2020, (int)date('Y') + 1, (int)date('Y'));
    $month = $num('month', 1, 12, (int)date('n'));
    if (!isset($get['filter'])) {
        $stmt = $db->prepare("SELECT MAX(p.purchase_date) FROM purchases p JOIN courses c ON p.course_id=c.id WHERE c.client_id=?");
        $stmt->execute([$clientId]);
        if ($last = $stmt->fetchColumn()) { $year = (int)date('Y', strtotime($last)); $month = (int)date('n', strtotime($last)); }
    }
    $q = $num('quarter', 1, 4, (int)ceil($month / 3));

    if ($mode === 'year') {
        $r = ["{$year}-01-01", "{$year}-12-31", "שנת {$year}"];
        $step = fn(int $d) => 'filter=year&year=' . ($year + $d);
    } elseif ($mode === 'quarter') {
        $d = quarterDates($year, $q);
        $r = [$d['start'], $d['end'], "רבעון {$q} של {$year}"];
        $step = function (int $d) use ($year, $q) { $i = $year * 4 + $q - 1 + $d; return 'filter=quarter&year=' . intdiv($i, 4) . '&quarter=' . ($i % 4 + 1); };
    } else {
        $first = sprintf('%04d-%02d-01', $year, $month);
        $r = [$first, date('Y-m-t', strtotime($first)), "{$months[$month]} {$year}"];
        $step = function (int $d) use ($year, $month) { $i = $year * 12 + $month - 1 + $d; return 'filter=month&year=' . intdiv($i, 12) . '&month=' . ($i % 12 + 1); };
    }
    $q = $mode === 'quarter' ? $q : (int)ceil($month / 3);
    return ['mode' => $mode, 'from' => $r[0], 'to' => $r[1], 'label' => $r[2],
        'prev' => $step(-1), 'next' => $r[1] < date('Y-m-d') ? $step(1) : null,
        'modes' => ['month' => 'filter=month&year=' . $year . '&month=' . ($mode === 'quarter' ? $q * 3 : $month),
                    'quarter' => "filter=quarter&year={$year}&quarter={$q}", 'year' => "filter=year&year={$year}"]];
}

/** ימים בתצוגת חודש, חודשים ברבעון ובשנה */
function portalChart(array $purchases, array $period): array {
    $daily = $period['mode'] === 'month';
    $sum = [];
    for ($d = new DateTime($period['from']), $end = new DateTime($period['to']); $d <= $end; $d->modify($daily ? '+1 day' : '+1 month')) {
        $sum[$d->format($daily ? 'd/m' : 'm/Y')] = 0.0;
    }
    foreach ($purchases as $p) $sum[date($daily ? 'd/m' : 'm/Y', strtotime($p['purchase_date']))] += (float)$p['amount'];
    return ['labels' => array_keys($sum), 'values' => array_values($sum)];
}

/** רק דוחות שכבר נשלחו ללקוח או שולמו: לניסים יש 3 ימים לעבור על דוח חדש לפני שהלקוח רואה אותו */
const PORTAL_REPORTS_WHERE = "client_id=? AND (sent_at IS NOT NULL OR is_paid=1) AND pdf_path IS NOT NULL";

/**
 * $base: כתובת הדף לקישורי התקופה, כולל ? או & בסופה. $pdfUrl: תחילית להורדת PDF.
 * $preview: צפייה של המנהל, בלי כפתורי חשבון ובלי סנכרון.
 */
function renderPortal(PDO $db, array $client, array $get, string $base, string $pdfUrl, bool $preview): void {
    $id     = (int)$client['id'];
    $period = portalPeriod($db, $id, $get);
    $s      = clientSalesSummary($db, $client, $period['from'], $period['to']);
    $chart  = portalChart($s['purchases'], $period);
    $json   = fn($v) => json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);

    $stmt = $db->prepare("SELECT * FROM reports WHERE " . PORTAL_REPORTS_WHERE . " ORDER BY year DESC, quarter_number DESC");
    $stmt->execute([$id]);
    $reports = $stmt->fetchAll();
    $stmt = $db->prepare("SELECT name FROM courses WHERE client_id=? AND status='active' ORDER BY name");
    $stmt->execute([$id]);
    $courses = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $synced  = getSetting($db, 'icount_last_sync');
    $flash   = $preview ? null : getFlash();
    $rate    = rtrim(rtrim(number_format($s['rate'], 2, '.', ''), '0'), '.');
    ?>
<!DOCTYPE html>
<html lang="he" dir="rtl">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>המכירות שלי | קורסילנד</title>
  <link rel="stylesheet" href="/dashboard/assets/style.css">
  <style>
    .p-wrap{max-width:980px;margin:0 auto;padding:24px 16px 60px}
    .p-top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:20px}
    .p-top .brand{color:var(--purple);font-weight:700;font-size:1.25rem}
    .p-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
    .p-period{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:20px}
    .p-chart{position:relative;height:240px}
    .p-net{background:var(--purple);color:#fff}
    .stat-card.p-net .label,.stat-card.p-net .p-num{color:#fff}
    .p-num{font-size:1.5rem;font-weight:700}
    .p-preview{background:var(--yellow-light);color:#7c4a03;padding:10px 16px;text-align:center;font-size:.9rem}
    .stats-grid{grid-template-columns:repeat(4,1fr);gap:14px}
    .card{padding:20px}
    @media(max-width:768px){.stats-grid{grid-template-columns:1fr 1fr}.stat-card{padding:14px}.p-num{font-size:1.2rem}.p-chart{height:200px}
      .p-tbl td,.p-tbl th{padding:10px 6px;font-size:.85rem}}
  </style>
</head>
<body>
<?php if ($preview): ?><div class="p-preview">כך <?= escape($client['name']) ?> רואה את האזור האישי. <a href="/dashboard/clients/view.php?id=<?= $id ?>">חזרה לדשבורד</a></div><?php endif; ?>
<main class="p-wrap">
  <header class="p-top">
    <div><div class="brand">קורסילנד</div><h1 style="font-size:1.2rem;">שלום <?= escape($client['name']) ?></h1>
      <?php if ($courses): ?><div class="text-muted text-small"><?= escape(implode(', ', $courses)) ?></div><?php endif; ?></div>
    <?php if (!$preview): ?>
    <div class="p-actions">
      <a href="/portal/account.php" class="btn btn-ghost btn-sm">החלפת סיסמה</a>
      <form method="POST" action="/portal/logout.php"><input type="hidden" name="csrf_token" value="<?= csrfToken() ?>"><button type="submit" class="btn btn-outline btn-sm">יציאה</button></form>
    </div>
    <?php endif; ?>
  </header>
  <?php if ($flash): ?><div class="alert alert-<?= escape($flash['type']) ?>"><?= escape($flash['msg']) ?></div><?php endif; ?>

  <div class="p-period">
    <div class="p-actions">
      <?php foreach (['month' => 'חודש', 'quarter' => 'רבעון', 'year' => 'שנה'] as $m => $label): ?>
        <a href="<?= escape($base . $period['modes'][$m]) ?>" class="btn btn-sm <?= $period['mode'] === $m ? 'btn-primary' : 'btn-ghost' ?>"<?= $period['mode'] === $m ? ' aria-current="true"' : '' ?>><?= $label ?></a>
      <?php endforeach; ?>
    </div>
    <div class="p-actions">
      <a href="<?= escape($base . $period['prev']) ?>" class="btn btn-ghost btn-sm" aria-label="התקופה הקודמת">→</a>
      <strong><?= escape($period['label']) ?></strong>
      <?php if ($period['next']): ?><a href="<?= escape($base . $period['next']) ?>" class="btn btn-ghost btn-sm" aria-label="התקופה הבאה">←</a><?php endif; ?>
    </div>
  </div>

  <div class="stats-grid">
    <div class="stat-card"><span class="label">מכירות</span><span class="p-num"><?= $s['count'] ?></span></div>
    <div class="stat-card"><span class="label">הכנסה</span><span class="p-num"><?= formatMoney($s['total']) ?></span></div>
    <div class="stat-card"><span class="label">עמלה (<?= $rate ?>%)</span><span class="p-num"><?= formatMoney($s['commission']) ?></span></div>
    <div class="stat-card p-net"><span class="label">נטו</span><span class="p-num"><?= formatMoney($s['net']) ?></span></div>
  </div>

  <?php if ($s['count']): ?>
  <div class="card"><div class="p-chart"><canvas id="pChart" role="img" aria-label="הכנסות לאורך התקופה"></canvas></div></div>
  <div class="card">
    <div class="card-header"><h3>המכירות</h3></div>
    <div class="table-wrap"><table class="p-tbl">
      <thead><tr><th>תאריך</th><th>מי קנה</th><?php if (count($s['breakdown']) > 1): ?><th>קורס</th><?php endif; ?><th>סכום</th></tr></thead>
      <tbody><?php foreach (array_reverse($s['purchases']) as $p): ?>
        <tr><td><?= formatDate($p['purchase_date']) ?></td><td><?= escape($p['buyer_name'] ?: 'ללא שם') ?></td><?php if (count($s['breakdown']) > 1): ?><td><?= escape($p['course_name']) ?></td><?php endif; ?><td><?= formatMoney((float)$p['amount']) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </div>
  <?php else: ?>
  <div class="card" style="text-align:center;line-height:1.8;">
    <h3>אין מכירות בתקופה הזאת</h3>
    <p>זה זמן טוב לספר על הקורס: פוסט או סטורי עם קישור לדף, או הודעה אישית לחמישה אנשים שהוא יכול לעזור להם.</p>
  </div>
  <?php endif; ?>

  <div class="card">
    <div class="card-header"><h3>דוחות רבעוניים</h3></div>
    <?php if (!$reports): ?><p class="text-muted">הדוחות יופיעו כאן אחרי שיישלחו אליך במייל, בתחילת כל רבעון.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="p-tbl">
      <thead><tr><th>תקופה</th><th>נטו</th><th>מצב</th><th></th></tr></thead>
      <tbody><?php foreach ($reports as $r): ?>
        <tr><td>רבעון <?= (int)$r['quarter_number'] ?> של <?= (int)$r['year'] ?></td><td><?= formatMoney((float)$r['net_amount']) ?></td>
          <td><?php if ($r['is_paid']): ?><span class="badge badge-green">שולם</span>
            <?php elseif (!$r['total_sales']): ?><span class="badge badge-gray">אין מכירות</span>
            <?php elseif (!empty($r['invoice_received'])): ?><span class="badge badge-purple">החשבונית התקבלה</span>
            <?php else: ?><span class="badge badge-yellow">ממתין לחשבונית</span><?php endif; ?></td>
          <td><a href="<?= escape($pdfUrl . (int)$r['id']) ?>">PDF</a></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <p class="text-muted text-small" id="pSync">הנתונים עודכנו: <?= $synced ? formatDateTime($synced) : 'עדיין לא' ?></p>
</main>
<?php if ($s['count']): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
if (window.Chart) new Chart(document.getElementById('pChart'), {
  type: 'bar',
  data: { labels: <?= $json($chart['labels']) ?>, datasets: [{ data: <?= $json($chart['values']) ?>, backgroundColor: '#7C3AED', borderRadius: 4, maxBarThickness: 48 }] },
  options: { responsive: true, maintainAspectRatio: false,
    plugins: { legend: { display: false }, tooltip: { rtl: true, callbacks: { label: c => ' ₪' + c.parsed.y.toLocaleString('he-IL') } } },
    scales: { y: { beginAtZero: true, ticks: { callback: v => '₪' + v.toLocaleString('he-IL') } }, x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true } } } }
});
</script>
<?php endif; ?>
<?php if (!$preview): ?>
<script>
fetch('/portal/sync.php', { method: 'POST', body: new URLSearchParams({ csrf_token: <?= $json(csrfToken()) ?> }) })
  .then(r => r.json()).then(d => {
    if (d.changed) location.reload();
    else if (d.synced_at) document.getElementById('pSync').textContent = 'הנתונים עודכנו: ' + d.synced_at;
  }).catch(() => {});
</script>
<?php endif; ?>
</body>
</html>
<?php }
