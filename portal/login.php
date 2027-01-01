<?php
require_once __DIR__ . '/_page.php';
startPortalSession();
$db = getDB();
ensurePortalSchema($db);
if (portalClient($db)) redirect('/portal/');

$error = '';
$email = (string)($_POST['email'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'הדף היה פתוח זמן רב. אפשר לנסות שוב.';
    } else {
        $error = portalLogin($db, $email, (string)($_POST['password'] ?? ''));
        if ($error === null) redirect('/portal/');
    }
}
$flash = getFlash();
portalCard('כניסה לאזור האישי',
    ($flash ? '<div class="alert alert-success">' . escape($flash['msg']) . '</div>' : '')
    . '<form method="POST">' . csrfField()
    . '<div class="form-group"><label for="email">מייל</label><input type="email" id="email" name="email" class="form-control" dir="ltr" autocomplete="username" required value="' . escape($email) . '"></div>'
    . '<div class="form-group"><label for="password">סיסמה</label><input type="password" id="password" name="password" class="form-control" dir="ltr" autocomplete="current-password" required></div>'
    . '<button type="submit" ' . PORTAL_SUBMIT . '>כניסה</button></form>'
    . '<p style="text-align:center;margin-top:16px;font-size:.9rem;"><a href="/portal/forgot.php">שכחתי סיסמה</a></p>', $error);
