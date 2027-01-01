<?php
require_once __DIR__ . '/_page.php';
startPortalSession();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $db    = getDB();
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $ip    = visitorIp();
    $limit = tooManyAttempts($db, ["reset:{$email}" => [3, 3600], "reset-ip:{$ip}" => [10, 3600]]);
    // אותה תשובה תמיד, ולפני השליחה, כדי לא להסגיר אילו מיילים רשומים
    portalCard('איפוס סיסמה', '<div class="alert alert-success">אם הכתובת רשומה אצלנו, נשלח אליה עכשיו קישור לבחירת סיסמה חדשה. כדאי לבדוק גם בספאם.</div>'
        . '<p style="text-align:center;"><a href="/portal/login.php">חזרה לכניסה</a></p>');
    session_write_close();
    if (function_exists('litespeed_finish_request')) litespeed_finish_request();
    elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    if (!$limit) sendResetIfExists($db, $email);
    exit;
}
portalCard('איפוס סיסמה', '<form method="POST">' . csrfField()
    . '<div class="form-group"><label for="email">המייל שלך</label><input type="email" id="email" name="email" class="form-control" dir="ltr" autocomplete="username" required></div>'
    . '<button type="submit" ' . PORTAL_SUBMIT . '>שלחו לי קישור</button></form>'
    . '<p style="text-align:center;margin-top:16px;font-size:.9rem;"><a href="/portal/login.php">חזרה לכניסה</a></p>');
