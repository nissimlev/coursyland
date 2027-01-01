<?php
// מסגרת הדפים של אזור הלקוח. נטען מתוך דפים אחרים בלבד.
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === '_page.php') { http_response_code(404); exit; }
require_once __DIR__ . '/../dashboard/includes/client_auth.php';

/** דף עם כרטיס אחד באמצע: כניסה, איפוס ובחירת סיסמה */
function portalCard(string $title, string $inner, string $error = ''): void { ?>
<!DOCTYPE html>
<html lang="he" dir="rtl">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <meta name="referrer" content="no-referrer">
  <title><?= escape($title) ?> | קורסילנד</title>
  <link rel="stylesheet" href="/dashboard/assets/style.css">
</head>
<body>
<div class="login-page"><div class="login-card">
  <div class="logo"><h1>קורסילנד</h1><p><?= escape($title) ?></p></div>
  <?php if ($error): ?><div class="alert alert-error" role="alert"><?= escape($error) ?></div><?php endif; ?>
  <?= $inner ?>
</div></div>
</body>
</html>
<?php }

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . csrfToken() . '">';
}

function passwordFields(): string {
    return '<div class="form-group"><label for="p1">סיסמה חדשה (10 תווים לפחות)</label>'
        . '<input type="password" id="p1" name="password" class="form-control" dir="ltr" autocomplete="new-password" minlength="10" required></div>'
        . '<div class="form-group"><label for="p2">אותה סיסמה שוב</label>'
        . '<input type="password" id="p2" name="password2" class="form-control" dir="ltr" autocomplete="new-password" minlength="10" required></div>';
}

const PORTAL_SUBMIT = 'class="btn btn-primary" style="width:100%;justify-content:center;padding:12px;"';
