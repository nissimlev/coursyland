<?php
// שולח למנהל דוגמה של המייל ללקוח. הלקוח לא מקבל כלום והדוח לא מסומן כנשלח.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/client_mail.php';

startSession();
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); die('Method Not Allowed'); }
verifyCsrf();

$db = getDB();
$id = (int)($_POST['report_id'] ?? 0);
$to = trim((string)getSetting($db, 'notify_email'));
$error = filter_var($to, FILTER_VALIDATE_EMAIL) ? sendClientReport($db, $id, $to) : 'קודם הגדר את הכתובת שלך בדף הדוחות.';
flashMessage($error ? 'error' : 'success', $error ?: "הדוגמה נשלחה אליך ל-{$to}. הלקוח לא קיבל כלום.");
redirect('/dashboard/reports/view.php?id=' . $id);
