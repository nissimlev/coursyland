<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/reports.php';

startSession();
requireLogin();

$db       = getDB();
$clientId = (int)($_GET['client_id'] ?? $_POST['client_id'] ?? 0);
$clients  = $db->query("SELECT id, name, subscription_type FROM clients ORDER BY name")->fetchAll();
$errors   = [];
$success  = '';

// בנה מפה id => subscription_type לשימוש ב-JS ולחישוב ברירת מחדל
$clientTypes = [];
foreach ($clients as $c) {
    $clientTypes[$c['id']] = $c['subscription_type'];
}

// עמלת ברירת מחדל לפי לקוח נבחר (GET)
$defaultCommRate = 5.00;
if ($clientId && isset($clientTypes[$clientId])) {
    $defaultCommRate = subscriptionCommissionRate($clientTypes[$clientId]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $clientId      = (int)($_POST['client_id'] ?? 0);
    $year          = (int)($_POST['year'] ?? date('Y'));
    $quarterNumber = (int)($_POST['quarter_number'] ?? 1);

    if (!$clientId)      $errors[] = 'בחר לקוח.';
    if ($year < 2020)    $errors[] = 'שנה לא תקינה.';
    if ($quarterNumber < 1 || $quarterNumber > 4) $errors[] = 'בחר רבעון תקין.';

    if (empty($errors)) {
        $stmt = $db->prepare("SELECT * FROM clients WHERE id=?");
        $stmt->execute([$clientId]);
        $client = $stmt->fetch();

        // העמלה מחושבת תמיד לפי סוג הלקוח, לא לפי מה שנשלח מהטופס
        try {
            if (!$client) throw new RuntimeException('הלקוח לא נמצא.');
            $reportId = generateQuarterReport($db, $client, $year, $quarterNumber);
            flashMessage('success', 'הדוח הופק בהצלחה: ' . quarterKey($year, $quarterNumber));
            redirect("/dashboard/reports/view.php?id={$reportId}");
        } catch (Exception $e) {
            $errors[] = 'שגיאה בהפקת הדוח: ' . $e->getMessage();
        }
    }
}

$currentQ = currentQuarter();
$lastQ    = lastEndedQuarter();
?>
<!DOCTYPE html>
<html lang="he" dir="rtl">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>הפקת דוח — CoursyLand Admin</title>
  <link rel="stylesheet" href="/dashboard/assets/style.css">
</head>
<body>
<div class="layout">
  <?php require_once __DIR__ . '/../includes/layout.php'; renderSidebar('reports'); ?>
  <div class="main-content">
    <div class="topbar">
      <h2>הפקת דוח רבעוני</h2>
      <div class="topbar-actions"><a href="list.php" class="btn btn-ghost btn-sm">← חזרה</a></div>
    </div>
    <div class="page-body">
      <?php foreach ($errors as $e): ?>
        <div class="alert alert-error"><?= escape($e) ?></div>
      <?php endforeach; ?>

      <div class="card" style="max-width:540px;">
        <div class="card-header"><h3>לכל הלקוחות</h3></div>
        <p class="text-muted text-small mb-2">הדוחות מופקים לבד בתחילת כל רבעון. כאן אפשר להפיק ידנית. דוח שכבר נשלח או שולם לא ישתנה.</p>
        <form method="POST" action="/dashboard/api/generate_all_reports.php">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <div class="form-row">
            <div class="form-group">
              <label>שנה</label>
              <select name="year" class="form-control">
                <?php for ($y = (int)date('Y'); $y >= 2023; $y--): ?>
                  <option value="<?= $y ?>" <?= $y === $lastQ['year'] ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
              </select>
            </div>
            <div class="form-group">
              <label>רבעון</label>
              <select name="quarter_number" class="form-control">
                <?php for ($q = 1; $q <= 4; $q++): ?>
                  <option value="<?= $q ?>" <?= $q === $lastQ['quarter'] ? 'selected' : '' ?>>Q<?= $q ?> (<?= ['', 'ינואר–מרץ', 'אפריל–יוני', 'יולי–ספטמבר', 'אוקטובר–דצמבר'][$q] ?>)</option>
                <?php endfor; ?>
              </select>
            </div>
          </div>
          <button type="submit" class="btn btn-primary">הפק לכל הלקוחות</button>
        </form>
      </div>

      <div class="card" style="max-width:540px;">
        <div class="card-header"><h3>ללקוח אחד</h3></div>
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <div class="form-group">
            <label>לקוח *</label>
            <select name="client_id" class="form-control" required>
              <option value="">בחר לקוח</option>
              <?php foreach ($clients as $c): ?>
                <option value="<?= $c['id'] ?>" <?= $c['id'] === $clientId ? 'selected' : '' ?>><?= escape($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label>שנה *</label>
              <select name="year" class="form-control">
                <?php // (int): date() מחזיר מחרוזת, ו-=== מול int לא סימן אף שנה כנבחרת
                for ($y = (int)date('Y'); $y >= 2023; $y--): ?>
                  <option value="<?= $y ?>" <?= $y === (int)($_POST['year'] ?? $currentQ['year']) ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
              </select>
            </div>
            <div class="form-group">
              <label>רבעון *</label>
              <select name="quarter_number" class="form-control">
                <?php for ($q = 1; $q <= 4; $q++): ?>
                  <option value="<?= $q ?>" <?= $q === $currentQ['quarter'] ? 'selected' : '' ?>>
                    Q<?= $q ?> (<?= ['', 'ינואר–מרץ', 'אפריל–יוני', 'יולי–ספטמבר', 'אוקטובר–דצמבר'][$q] ?>)
                  </option>
                <?php endfor; ?>
              </select>
            </div>
          </div>
          <div class="form-group">
            <label>אחוז עמלה (%)</label>
            <input type="number" step="0.01" name="commission_rate" id="commission_rate" value="<?= $defaultCommRate ?>" class="form-control" readonly style="background:#f3f4f6;cursor:not-allowed;">
            <div class="text-muted text-small mt-1">מחושב אוטומטית · עוסק מורשה = 5% | עוסק פטור = 23%</div>
          </div>
          <div style="display:flex;gap:10px;">
            <button type="submit" class="btn btn-primary">הפק דוח PDF</button>
            <a href="list.php" class="btn btn-ghost">ביטול</a>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>
<script src="/dashboard/assets/script.js?v=2"></script>
<script>
// עדכון אוטומטי של עמלה לפי סוג לקוח
const clientRates = <?= json_encode($clientTypes) ?>;

document.querySelector('[name=client_id]').addEventListener('change', function() {
    const type = clientRates[this.value] || 'authorized';
    document.getElementById('commission_rate').value = (type === 'exempt') ? '23.00' : '5.00';
});
</script>
</body>
</html>
