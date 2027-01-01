<?php
// מחיקת דוח רבעוני + קובץ ה-PDF שלו. המכירות לא נמחקות.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/reports.php';

startSession();
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); die('Method Not Allowed'); }
verifyCsrf();

// מניעת Open Redirect — רק דפים פנימיים
$return = $_POST['return_url'] ?? '';
if (!preg_match('#^/dashboard/(reports/list\.php|clients/view\.php\?id=\d+$)#', $return)) {
    $return = '/dashboard/reports/list.php';
}

$db   = getDB();
$stmt = $db->prepare("SELECT r.*, c.name AS client_name FROM reports r JOIN clients c ON r.client_id=c.id WHERE r.id=?");
$stmt->execute([(int)($_POST['report_id'] ?? 0)]);
$report = $stmt->fetch();
if (!$report) { flashMessage('error', 'הדוח לא נמצא.'); redirect($return); }

// הסימון קודם למחיקה: בלעדיו ה-Cron היה מפיק את הדוח מחדש
setSetting($db, reportDeletedKey((int)$report['client_id'], $report['quarter']), date('Y-m-d H:i:s'));
$db->prepare("DELETE FROM reports WHERE id=?")->execute([$report['id']]);

$pdf = $report['pdf_path'];
if ($pdf && strtolower(pathinfo($pdf, PATHINFO_EXTENSION)) === 'pdf' && is_file($pdf)) @unlink($pdf);

flashMessage('success', "הדוח {$report['quarter']} של {$report['client_name']} נמחק.");
redirect($return);
