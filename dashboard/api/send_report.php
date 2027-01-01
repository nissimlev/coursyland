<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/client_mail.php';

startSession();
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); die('Method Not Allowed'); }
verifyCsrf();

$error = sendClientReport(getDB(), (int)($_POST['report_id'] ?? 0));
flashMessage($error ? 'error' : 'success', $error ? "המייל לא נשלח. {$error}" : 'הדוח נשלח ללקוח.');

// מניעת Open Redirect — מאפשר רק URLs פנימיים
$returnUrl = $_POST['return_url'] ?? '';
$safe = preg_match('#^/dashboard/(reports/(list|view)\.php)#', $returnUrl);
redirect($safe ? $returnUrl : '/dashboard/reports/list.php');
