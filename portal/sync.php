<?php
// עדכון מ-iCount כשלקוח נכנס, לכל היותר פעם ב-10 דקות לכל הלקוחות יחד.
// מחזיר רק אם *שלו* השתנה משהו, בלי פרטים על הסנכרון הכללי.
require_once __DIR__ . '/_page.php';
require_once __DIR__ . '/../dashboard/includes/icount.php';
startPortalSession();
header('Content-Type: application/json; charset=utf-8');
$db = getDB();
ensurePortalSchema($db);
$client = portalClient($db);
if (!$client) { http_response_code(401); echo '{}'; exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo '{}'; exit; }
verifyCsrf();
session_write_close();

$mine = function () use ($db, $client): string {
    $stmt = $db->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS t FROM purchases p JOIN courses c ON p.course_id=c.id WHERE c.client_id=?");
    $stmt->execute([$client['id']]);
    return implode('|', $stmt->fetch());
};
$last    = (string)getSetting($db, 'icount_last_sync');
$attempt = (string)getSetting($db, 'portal_sync_attempt');
$changed = false;
if (time() - (int)strtotime(max($last, $attempt)) >= 600) {
    setSetting($db, 'portal_sync_attempt', date('Y-m-d H:i:s')); // לפני המשיכה: כניסות במקביל לא יסנכרנו כולן
    try {
        $before = $mine();
        (new ICountClient())->syncAllCourses('getDB', true);
        $last = date('Y-m-d H:i:s');
        setSetting($db, 'icount_last_sync', $last);
        $changed = $before !== $mine();
    } catch (Throwable $e) {
        error_log('Portal sync failed: ' . $e->getMessage());
    }
}
echo json_encode(['changed' => $changed, 'synced_at' => $last ? formatDateTime($last) : null]);
