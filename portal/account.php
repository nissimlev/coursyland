<?php
// "הפרטים שלי": שם, טלפון, מייל וסיסמה של הלקוח המחובר
require_once __DIR__ . '/_page.php';
startPortalSession();
$db     = getDB();
ensurePortalSchema($db);
$client = requirePortalClient($db);
$error  = '';
$action = (string)($_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $done = '';
    // מייל וסיסמה הם המפתח לחשבון, ולכן דורשים את הסיסמה הנוכחית
    if ($action === 'email' || $action === 'password') {
        $stmt = $db->prepare("SELECT password_hash FROM client_logins WHERE client_id=?");
        $stmt->execute([$client['id']]);
        $key = "portal-change:{$client['id']}";
        if (tooManyAttempts($db, [$key => [5, 900]])) $error = 'יותר מדי ניסיונות. אפשר לנסות שוב בעוד רבע שעה.';
        elseif (!password_verify((string)($_POST['current'] ?? ''), (string)$stmt->fetchColumn())) $error = 'הסיסמה הנוכחית שגויה.';
        else clearAttempts($db, $key);
    }
    if ($error === '' && $action === 'details') {
        $error = (string)updateClientDetails($db, $client, (string)($_POST['name'] ?? ''), (string)($_POST['phone'] ?? ''));
        $done  = 'הפרטים נשמרו.';
    } elseif ($error === '' && $action === 'email') {
        $email = trim((string)($_POST['email'] ?? ''));
        if (mb_strtolower($email) === mb_strtolower($client['email'])) $error = 'זו כבר הכתובת שלך.';
        else $error = (string)requestEmailChange($db, $client, $email);
        $done = "שלחנו קישור אישור ל-{$email}. הכתובת תתחלף רק אחרי לחיצה עליו.";
    } elseif ($error === '' && $action === 'password') {
        $pass  = (string)($_POST['password'] ?? '');
        $error = (string)passwordProblem($pass, (string)($_POST['password2'] ?? ''));
        if ($error === '') {
            setClientPassword($db, (int)$client['id'], $pass);
            openPortalSession($db, (int)$client['id']);
        }
        $done = 'הסיסמה הוחלפה.';
    }
    if ($error === '' && $done !== '') {
        flashMessage('success', $done);
        redirect('/portal/account.php');
    }
}

$keep  = fn(string $act, string $field, string $saved) => escape($action === $act ? (string)($_POST[$field] ?? '') : $saved);
$flash = getFlash();
$cur   = fn(string $id) => '<div class="form-group"><label for="' . $id . '">הסיסמה הנוכחית</label><input type="password" id="' . $id . '" name="current" class="form-control" dir="ltr" autocomplete="current-password" required></div>';
$head  = fn(string $t) => '<h2 style="font-size:1.05rem;margin:28px 0 14px;padding-top:20px;border-top:1px solid var(--gray-200);">' . $t . '</h2>';

portalCard('הפרטים שלי',
    ($flash ? '<div class="alert alert-success" role="status">' . escape($flash['msg']) . '</div>' : '')
    . '<form method="POST">' . csrfField() . '<input type="hidden" name="action" value="details">'
    . '<div class="form-group"><label for="name">שם</label><input type="text" id="name" name="name" class="form-control" autocomplete="name" maxlength="100" required value="' . $keep('details', 'name', (string)$client['name']) . '"></div>'
    . '<div class="form-group"><label for="phone">טלפון</label><input type="tel" id="phone" name="phone" class="form-control" dir="ltr" autocomplete="tel" maxlength="20" value="' . $keep('details', 'phone', (string)$client['phone']) . '"></div>'
    . '<button type="submit" ' . PORTAL_SUBMIT . '>שמירת שם וטלפון</button></form>'
    . $head('החלפת מייל')
    . '<form method="POST">' . csrfField() . '<input type="hidden" name="action" value="email">'
    . '<p class="text-muted text-small" style="margin-bottom:12px;">המייל משמש לכניסה ולקבלת הדוחות. נשלח קישור אישור לכתובת החדשה.</p>'
    . '<div class="form-group"><label for="email">מייל</label><input type="email" id="email" name="email" class="form-control" dir="ltr" autocomplete="email" required value="' . $keep('email', 'email', (string)$client['email']) . '"></div>'
    . $cur('c1') . '<button type="submit" ' . PORTAL_SUBMIT . '>שליחת קישור אישור</button></form>'
    . $head('החלפת סיסמה')
    . '<form method="POST">' . csrfField() . '<input type="hidden" name="action" value="password">'
    . $cur('c2') . passwordFields() . '<button type="submit" ' . PORTAL_SUBMIT . '>החלפת סיסמה</button></form>'
    . '<p style="text-align:center;margin-top:20px;font-size:.9rem;"><a href="/portal/">חזרה למכירות שלי</a></p>', $error);
