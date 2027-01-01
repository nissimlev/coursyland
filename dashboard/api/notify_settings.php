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
setSetting($db, 'notify_email', $email);

if (($_POST['action'] ?? '') === 'test' && $email !== '') {
    $last    = lastEndedQuarter();
    $quarter = quarterKey($last['year'], $last['quarter']);
    $ok = notifyOwner($db, "ניסיון: הדוחות הרבעוניים מוכנים: {$quarter}",
        buildOwnerReportBody($db, $quarter, 'זה מייל ניסיון. כך ייראה המייל בכל סוף רבעון.'));
    flashMessage($ok ? 'success' : 'error', $ok ? 'מייל ניסיון יצא אליך. אם הוא לא מגיע, בדוק בספאם.' : 'שליחת מייל הניסיון נכשלה.');
} else {
    flashMessage('success', $email === '' ? 'ההתראות במייל כובו.' : 'הכתובת נשמרה.');
}
redirect('/dashboard/reports/list.php');
