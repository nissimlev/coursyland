<?php
// הפקה ידנית של דוח רבעוני לכל הלקוחות, מדף "הפקת דוח"
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/reports.php';

startSession();
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); die('Method Not Allowed'); }
verifyCsrf();

$year = (int)($_POST['year'] ?? 0);
$q    = (int)($_POST['quarter_number'] ?? 0);
if ($year < 2020 || $year > (int)date('Y') || $q < 1 || $q > 4) {
    flashMessage('error', 'בחר שנה ורבעון תקינים.');
    redirect('/dashboard/reports/generate.php');
}

@set_time_limit(300);
$result = generateAllReports(getDB(), $year, $q, false);
flashMessage($result['errors'] ? 'error' : 'success', $result['message']);
redirect('/dashboard/reports/list.php?quarter=' . quarterKey($year, $q));
