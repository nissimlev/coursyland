<?php
// בחירת סיסמה מקישור חד-פעמי. פתיחת הקישור לא מממשת אותו, כי סורקי מייל פותחים קישורים.
require_once __DIR__ . '/_page.php';
startPortalSession();
header('Referrer-Policy: no-referrer');
$db    = getDB();
ensurePortalSchema($db);
$token = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$error = '';

if (!clientIdByToken($db, $token)) {
    http_response_code(410);
    portalCard('הקישור לא בתוקף', '<p style="margin-bottom:16px;line-height:1.7;">הקישור כבר נוצל או שפג תוקפו. אפשר לקבל קישור חדש למייל.</p>'
        . '<a href="/portal/forgot.php" ' . PORTAL_SUBMIT . '>קישור חדש</a>');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $pass  = (string)($_POST['password'] ?? '');
    $error = (string)passwordProblem($pass, (string)($_POST['password2'] ?? ''));
    if ($error === '') {
        $id = consumeToken($db, $token);
        if (!$id) redirect('/portal/forgot.php');
        setClientPassword($db, $id, $pass);
        openPortalSession($db, $id);
        redirect('/portal/');
    }
}
portalCard('בחירת סיסמה', '<form method="POST" action="/portal/set-password.php">' . csrfField()
    . '<input type="hidden" name="t" value="' . escape($token) . '">' . passwordFields()
    . '<button type="submit" ' . PORTAL_SUBMIT . '>שמירה וכניסה</button></form>', $error);
