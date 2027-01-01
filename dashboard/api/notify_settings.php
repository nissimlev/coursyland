<?php
// כתובת המייל של המנהל להתראות על הפקה רבעונית + מייל ניסיון אליה
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/reports.php';
require_once __DIR__ . '/../includes/mailer.php';

startSession();
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); die('Method Not Allowed'); }
verifyCsrf();

$db    = getDB();
$email = trim((string)($_POST['notify_email'] ?? ''));
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    flashMessage('error', 'כתובת המייל לא תקינה.');
    redirect('/dashboard/reports/list.php');
}
$invoice = trim((string)($_POST['invoice_email'] ?? ''));
if ($invoice !== '' && !filter_var($invoice, FILTER_VALIDATE_EMAIL)) {
    flashMessage('error', 'הכתובת לחשבוניות לא תקינה.');
    redirect('/dashboard/reports/list.php');
}
setSetting($db, 'notify_email', $email);
setSetting($db, 'invoice_email', $invoice);
setSetting($db, 'auto_send_clients', empty($_POST['auto_send_clients']) ? '0' : '1');

if (($_POST['action'] ?? '') === 'test' && $email !== '') {
    $last    = lastEndedQuarter();
    $quarter = quarterKey($last['year'], $last['quarter']);
    $ok = notifyOwner($db, "ניסיון: הדוחות הרבעוניים מוכנים: {$quarter}",
        buildOwnerReportBody($db, $quarter, 'זה מייל ניסיון. כך ייראה המייל בכל סוף רבעון.'));
    flashMessage($ok ? 'success' : 'error', $ok ? 'מייל ניסיון יצא אליך. אם הוא לא מגיע, בדוק בספאם.' : 'שליחת מייל הניסיון נכשלה.');
} else {
    flashMessage('success', 'ההגדרות נשמרו.');
}
redirect('/dashboard/reports/list.php');
