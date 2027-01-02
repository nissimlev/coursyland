<?php
// אישור מייל חדש. נדרשת לחיצה, כי סורקי מייל פותחים קישורים לבד.
require_once __DIR__ . '/_page.php';
startPortalSession();
header('Referrer-Policy: no-referrer');
$db = getDB();
ensurePortalSchema($db);
$token  = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$change = emailChangeByToken($db, $token);

if ($change && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    if (confirmEmailChange($db, $token)) {
        flashMessage('success', 'המייל הוחלף. מעכשיו נכנסים עם הכתובת החדשה.');
        redirect(portalClient($db) ? '/portal/account.php' : '/portal/login.php');
    }
    $change = null;
}
if (!$change) {
    http_response_code(410);
    portalCard('הקישור לא בתוקף', '<p style="margin-bottom:16px;line-height:1.7;">הקישור כבר נוצל או שפג תוקפו. אפשר לבקש קישור חדש בדף "הפרטים שלי".</p><a href="/portal/account.php" ' . PORTAL_SUBMIT . '>לפרטים שלי</a>');
    exit;
}
portalCard('אישור מייל חדש', '<p style="margin-bottom:16px;line-height:1.7;">הכתובת החדשה: <strong dir="ltr">' . escape($change['new_email']) . '</strong></p>'
    . '<form method="POST" action="/portal/confirm-email.php">' . csrfField() . '<input type="hidden" name="t" value="' . escape($token) . '">'
    . '<button type="submit" ' . PORTAL_SUBMIT . '>אישור הכתובת</button></form>');
