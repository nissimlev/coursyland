<?php
// שינוי סיסמה ללקוח מחובר
require_once __DIR__ . '/_page.php';
startPortalSession();
$db     = getDB();
ensurePortalSchema($db);
$client = requirePortalClient($db);
$error  = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $stmt = $db->prepare("SELECT password_hash FROM client_logins WHERE client_id=?");
    $stmt->execute([$client['id']]);
    $pass = (string)($_POST['password'] ?? '');
    if (tooManyAttempts($db, ["portal-change:{$client['id']}" => [5, 900]])) $error = 'יותר מדי ניסיונות. אפשר לנסות שוב בעוד רבע שעה.';
    elseif (!password_verify((string)($_POST['current'] ?? ''), (string)$stmt->fetchColumn())) $error = 'הסיסמה הנוכחית שגויה.';
    else $error = (string)passwordProblem($pass, (string)($_POST['password2'] ?? ''));
    if ($error === '') {
        setClientPassword($db, (int)$client['id'], $pass);
        openPortalSession($db, (int)$client['id']);
        flashMessage('success', 'הסיסמה הוחלפה.');
        redirect('/portal/');
    }
}
portalCard('החלפת סיסמה', '<form method="POST">' . csrfField()
    . '<div class="form-group"><label for="c">הסיסמה הנוכחית</label><input type="password" id="c" name="current" class="form-control" dir="ltr" autocomplete="current-password" required></div>'
    . passwordFields() . '<button type="submit" ' . PORTAL_SUBMIT . '>שמירה</button></form>'
    . '<p style="text-align:center;margin-top:16px;font-size:.9rem;"><a href="/portal/">חזרה</a></p>', $error);
