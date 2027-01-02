<?php
/**
 * כניסת לקוחות (/portal/): חשבונות, סשן, הזמנות, איפוס סיסמה והגבלת ניסיונות.
 *
 * הסשן של הלקוח נפרד מזה של המנהל: עוגייה אחרת, ומפתח אחר ב-$_SESSION. דפי
 * הדשבורד בודקים admin_logged_in, שלעולם לא נכתב כאן.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/mailer.php';

// קבוע ולא מ-HTTP_HOST: אחרת אפשר לזייף את הכתובת שבקישור האיפוס
const PORTAL_URL          = 'https://coursyland.com/portal/';
const PORTAL_IDLE_SECONDS = 2 * 3600;
const PORTAL_MAX_SECONDS  = 12 * 3600;
const INVITE_TTL_SECONDS  = 7 * 86400;
const RESET_TTL_SECONDS   = 3600;

/** יוצר את הטבלאות פעם אחת. אין גישת DB בדיפלוי, אז זה קורה בשימוש הראשון. */
function ensurePortalSchema(PDO $db): void {
    if (getSetting($db, 'portal_schema') === '2') return;
    $db->exec("CREATE TABLE IF NOT EXISTS client_logins (
        client_id INT NOT NULL PRIMARY KEY,
        password_hash VARCHAR(255) NULL,
        token_hash CHAR(64) NULL,
        token_expires DATETIME NULL,
        session_version INT NOT NULL DEFAULT 1,
        blocked TINYINT NOT NULL DEFAULT 0,
        invited_at DATETIME NULL,
        last_login_at DATETIME NULL,
        FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        key_hash CHAR(64) NOT NULL,
        attempted_at DATETIME NOT NULL,
        nonce CHAR(16) NOT NULL,
        PRIMARY KEY (key_hash, attempted_at, nonce)
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS client_email_changes (
        client_id INT NOT NULL PRIMARY KEY,
        new_email VARCHAR(255) NOT NULL,
        token_hash CHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
    )");
    setSetting($db, 'portal_schema', '2');
}

// ===== הגבלת ניסיונות, בשרת ולא בסשן: סשן נמחק עם העוגייה =====

function ipInRange(string $ip, string $cidr): bool {
    [$net, $bits] = explode('/', $cidr);
    $a = @inet_pton($ip); $b = inet_pton($net); $bits = (int)$bits;
    if ($a === false || strlen($a) !== strlen($b)) return false;
    $bytes = intdiv($bits, 8); $rest = $bits % 8;
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    if ($rest === 0) return true;
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
}

/** ה-IP של הגולש. הכותרת של Cloudflare נחשבת רק כשהחיבור באמת הגיע מ-Cloudflare. */
function visitorIp(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    if ($cf === '' || !filter_var($cf, FILTER_VALIDATE_IP)) return $ip;
    $ranges = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];
    foreach ($ranges as $r) if (ipInRange($ip, $r)) return $cf;
    return $ip;
}

/**
 * רושם ניסיון ומחזיר true אם אחת המכסות נגמרה. הרישום לפני הבדיקה, כדי
 * שבקשות במקביל לא יעקפו את המכסה.
 * $limits: ['מפתח' => [כמות, שניות], ...]
 */
function tooManyAttempts(PDO $db, array $limits): bool {
    ensurePortalSchema($db);
    $db->prepare("DELETE FROM login_attempts WHERE attempted_at < ?")->execute([date('Y-m-d H:i:s', time() - 86400)]);
    $blocked = false;
    foreach ($limits as $key => [$max, $seconds]) {
        $hash = hash('sha256', $key);
        $db->prepare("INSERT INTO login_attempts (key_hash, attempted_at, nonce) VALUES (?,?,?)")
           ->execute([$hash, date('Y-m-d H:i:s'), bin2hex(random_bytes(8))]);
        $stmt = $db->prepare("SELECT COUNT(*) FROM login_attempts WHERE key_hash=? AND attempted_at > ?");
        $stmt->execute([$hash, date('Y-m-d H:i:s', time() - $seconds)]);
        if ((int)$stmt->fetchColumn() > $max) $blocked = true;
    }
    return $blocked;
}

function clearAttempts(PDO $db, string $key): void {
    $db->prepare("DELETE FROM login_attempts WHERE key_hash=?")->execute([hash('sha256', $key)]);
}

// ===== סשן הלקוח =====

function startPortalSession(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_name('CLPORTAL');
        session_start([
            'cookie_path'     => '/portal/',
            'cookie_httponly' => true,
            'cookie_secure'   => isset($_SERVER['HTTPS']),
            'cookie_samesite' => 'Lax', // Strict היה מציג דף כניסה למי שמגיע מהקישור במייל
            'use_strict_mode' => true,
        ]);
    }
    sendSecurityHeaders();
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
}

/** הלקוח המחובר, או null. נבדק מול ה-DB בכל בקשה, כדי שחסימה ושינוי סיסמה יחולו מיד. */
function portalClient(PDO $db): ?array {
    $id = (int)($_SESSION['portal_client_id'] ?? 0);
    if (!$id) return null;
    $now = time();
    if ($now - ($_SESSION['portal_seen'] ?? 0) <= PORTAL_IDLE_SECONDS
        && $now - ($_SESSION['portal_since'] ?? 0) <= PORTAL_MAX_SECONDS) {
        $stmt = $db->prepare("SELECT c.*, l.session_version FROM clients c JOIN client_logins l ON l.client_id=c.id WHERE c.id=? AND l.blocked=0 AND l.password_hash IS NOT NULL");
        $stmt->execute([$id]);
        $client = $stmt->fetch();
        if ($client && (int)$client['session_version'] === (int)($_SESSION['portal_version'] ?? 0)) {
            $_SESSION['portal_seen'] = $now;
            return $client;
        }
    }
    $_SESSION = [];
    return null;
}

function requirePortalClient(PDO $db): array {
    $client = portalClient($db);
    if (!$client) redirect('/portal/login.php');
    return $client;
}

function openPortalSession(PDO $db, int $clientId): void {
    $stmt = $db->prepare("SELECT session_version FROM client_logins WHERE client_id=?");
    $stmt->execute([$clientId]);
    session_regenerate_id(true);
    $_SESSION = [
        'portal_client_id' => $clientId,
        'portal_version'   => (int)$stmt->fetchColumn(),
        'portal_since'     => time(),
        'portal_seen'      => time(),
    ];
    $db->prepare("UPDATE client_logins SET last_login_at=? WHERE client_id=?")->execute([date('Y-m-d H:i:s'), $clientId]);
}

/** null = הצליח, אחרת הודעה. אותה הודעה למייל לא קיים, סיסמה שגויה וחשבון חסום. */
function portalLogin(PDO $db, string $email, string $password): ?string {
    $email   = mb_strtolower(trim($email));
    $ip      = visitorIp();
    $pairKey = "portal:{$email}|{$ip}";
    if (tooManyAttempts($db, [$pairKey => [5, 900], "portal-ip:{$ip}" => [30, 900], "portal-acct:{$email}" => [50, 3600]])) {
        return 'יותר מדי ניסיונות. אפשר לנסות שוב בעוד רבע שעה.';
    }
    $stmt = $db->prepare("SELECT l.client_id, l.password_hash FROM client_logins l JOIN clients c ON c.id=l.client_id
                          WHERE LOWER(c.email)=? AND l.blocked=0 AND l.password_hash IS NOT NULL");
    $stmt->execute([$email]);
    $rows = $stmt->fetchAll();
    // גם כשאין חשבון מחשבים hash, כדי שזמן התגובה לא יסגיר אילו מיילים קיימים
    if (!$rows) password_hash($password, PASSWORD_DEFAULT);
    foreach ($rows as $r) {
        if (password_verify($password, $r['password_hash'])) {
            clearAttempts($db, $pairKey);
            openPortalSession($db, (int)$r['client_id']);
            return null;
        }
    }
    return 'המייל או הסיסמה שגויים.';
}

// ===== סיסמה וקישורים =====

function passwordProblem(string $p, string $again): ?string {
    if (mb_strlen($p) < 10) return 'הסיסמה צריכה להיות באורך 10 תווים לפחות.';
    if (strlen($p) > 72)    return 'הסיסמה ארוכה מדי.';
    if ($p !== $again)      return 'שתי הסיסמאות לא זהות.';
    return null;
}

/** סיסמה חדשה מנתקת כל סשן פתוח ומבטלת כל קישור קיים */
function setClientPassword(PDO $db, int $clientId, string $password): void {
    $db->prepare("UPDATE client_logins SET password_hash=?, token_hash=NULL, token_expires=NULL, session_version=session_version+1 WHERE client_id=?")
       ->execute([password_hash($password, PASSWORD_DEFAULT), $clientId]);
}

/** קישור חד-פעמי לבחירת סיסמה. ב-DB נשמר רק hash שלו, וקישור קודם מתבטל. */
function issuePasswordLink(PDO $db, int $clientId, int $ttl): string {
    $token = bin2hex(random_bytes(32));
    $db->prepare("UPDATE client_logins SET token_hash=?, token_expires=? WHERE client_id=?")
       ->execute([hash('sha256', $token), date('Y-m-d H:i:s', time() + $ttl), $clientId]);
    return PORTAL_URL . 'set-password.php?t=' . $token;
}

function clientIdByToken(PDO $db, string $token): int {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return 0;
    $stmt = $db->prepare("SELECT client_id FROM client_logins WHERE token_hash=? AND token_expires > ? AND blocked=0");
    $stmt->execute([hash('sha256', $token), date('Y-m-d H:i:s')]);
    return (int)$stmt->fetchColumn();
}

/** מממש את הקישור פעם אחת בלבד, גם אם נשלחו שתי בקשות יחד */
function consumeToken(PDO $db, string $token): int {
    $id = clientIdByToken($db, $token);
    if (!$id) return 0;
    $stmt = $db->prepare("UPDATE client_logins SET token_hash=NULL, token_expires=NULL WHERE client_id=? AND token_hash=?");
    $stmt->execute([$id, hash('sha256', $token)]);
    return $stmt->rowCount() === 1 ? $id : 0;
}

// ===== מיילים =====

function portalMail(string $name, string $title, array $paragraphs, string $button, string $link): array {
    $e    = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $font = "font-family:Heebo,Arial,Helvetica,sans-serif;";
    $p    = "dir=\"rtl\" style=\"{$font}margin:0 0 12px;font-size:15px;line-height:1.7;color:#1f2937;text-align:right;\"";
    $body = implode('', array_map(fn($t) => "<p {$p}>{$e($t)}</p>", $paragraphs));
    $html = "<!DOCTYPE html><html dir=\"rtl\" lang=\"he\"><head><meta charset=\"UTF-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\"></head>
<body dir=\"rtl\" style=\"margin:0;padding:0;background:#f5f3ff;\">
<table role=\"presentation\" dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"background:#f5f3ff;\"><tr><td align=\"center\" style=\"padding:24px 12px;\">
<table role=\"presentation\" dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"max-width:600px;background:#ffffff;border-radius:14px;\"><tr>
<td dir=\"rtl\" align=\"right\" style=\"{$font}padding:28px 24px;text-align:right;color:#1f2937;\">
<div dir=\"rtl\" style=\"font-size:20px;font-weight:bold;color:#7c3aed;text-align:right;\">קורסילנד</div>
<h1 dir=\"rtl\" style=\"{$font}margin:16px 0 16px;font-size:22px;color:#1f2937;text-align:right;\">{$e($title)}</h1>
<p {$p}>שלום {$e($name)},</p>{$body}
<table role=\"presentation\" dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"margin:20px 0;\"><tr><td align=\"center\">
<a href=\"{$e($link)}\" style=\"{$font}display:inline-block;background:#7c3aed;color:#ffffff;font-size:17px;font-weight:bold;text-decoration:none;border-radius:10px;padding:14px 32px;\">{$e($button)}</a></td></tr></table>
<p dir=\"rtl\" style=\"{$font}margin:16px 0 0;font-size:15px;line-height:1.7;text-align:right;\">ניסים לוי, קורסילנד</p>
</td></tr></table></td></tr></table></body></html>";
    $text = "שלום {$name},\n\n" . implode("\n\n", $paragraphs) . "\n\n{$button}:\n{$link}\n\nניסים לוי, קורסילנד\n";
    return ['html' => $html, 'text' => $text];
}

function sendPortalMail(PDO $db, string $to, string $name, string $subject, array $mail): bool {
    $reply = trim((string)getSetting($db, 'invoice_email'));
    if (!filter_var($reply, FILTER_VALIDATE_EMAIL)) $reply = trim((string)getSetting($db, 'notify_email'));
    if (!filter_var($reply, FILTER_VALIDATE_EMAIL)) return false;
    return sendHtmlMail($to, $name, $subject, $mail['html'], $mail['text'], $reply, '');
}

function inviteMail(string $name, string $link): array {
    return portalMail($name, 'האזור האישי שלך מוכן', [
        'מעכשיו אפשר לראות בכל רגע את מצב המכירות שלך בקורסילנד: הכנסה, עמלה, נטו והדוחות הרבעוניים.',
        'שם המשתמש הוא כתובת המייל הזאת. נשאר רק לבחור סיסמה. הקישור אישי, ותקף לשבוע ולשימוש אחד.',
    ], 'לבחירת סיסמה', $link);
}

/** הזמנה ראשונה או קישור חדש. מחזיר הודעת שגיאה, או null. */
function inviteClient(PDO $db, array $client): ?string {
    ensurePortalSchema($db);
    $stmt = $db->prepare("SELECT COUNT(*) FROM client_logins l JOIN clients c ON c.id=l.client_id WHERE LOWER(c.email)=? AND c.id<>?");
    $stmt->execute([mb_strtolower($client['email']), $client['id']]);
    if ($stmt->fetchColumn()) return 'כתובת המייל הזאת כבר משמשת לכניסה של לקוח אחר.';

    $stmt = $db->prepare("SELECT blocked FROM client_logins WHERE client_id=?");
    $stmt->execute([$client['id']]);
    $row = $stmt->fetch();
    if ($row && $row['blocked']) return 'הגישה חסומה. קודם בטל את החסימה.';
    if (!$row) $db->prepare("INSERT INTO client_logins (client_id) VALUES (?)")->execute([$client['id']]);

    $link = issuePasswordLink($db, (int)$client['id'], INVITE_TTL_SECONDS);
    if (!sendPortalMail($db, $client['email'], $client['name'], 'האזור האישי שלך בקורסילנד', inviteMail($client['name'], $link))) {
        return 'המייל לא נשלח. בדוק שהוגדרה כתובת לתשובות בדף הדוחות.';
    }
    $db->prepare("UPDATE client_logins SET invited_at=? WHERE client_id=?")->execute([date('Y-m-d H:i:s'), $client['id']]);
    return null;
}

function sendResetIfExists(PDO $db, string $email): void {
    $stmt = $db->prepare("SELECT c.id, c.name, c.email FROM client_logins l JOIN clients c ON c.id=l.client_id WHERE LOWER(c.email)=? AND l.blocked=0");
    $stmt->execute([mb_strtolower(trim($email))]);
    foreach ($stmt->fetchAll() as $c) {
        $link = issuePasswordLink($db, (int)$c['id'], RESET_TTL_SECONDS);
        sendPortalMail($db, $c['email'], $c['name'], 'איפוס סיסמה לאזור האישי בקורסילנד', portalMail($c['name'], 'איפוס סיסמה', [
            'קיבלנו בקשה לאפס את הסיסמה שלך. הקישור תקף לשעה ולשימוש אחד.',
            'אם לא ביקשת איפוס, אפשר להתעלם מהמייל. הסיסמה הקיימת לא השתנתה.',
        ], 'לבחירת סיסמה חדשה', $link));
    }
}

// ===== עריכת פרטים ע"י הלקוח =====

function cleanLine(string $s): string {
    return trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $s));
}

/** שם וטלפון. מחזיר הודעת שגיאה, או null. המנהל מקבל מייל על שינוי, כי השם מופיע בדוחות. */
function updateClientDetails(PDO $db, array $client, string $name, string $phone): ?string {
    $name = cleanLine($name); $phone = cleanLine($phone);
    if (mb_strlen($name) < 2 || mb_strlen($name) > 100) return 'השם צריך להיות באורך 2 עד 100 תווים.';
    if ($phone !== '' && !preg_match('/^\+?[0-9][0-9 \-]{7,18}$/', $phone)) return 'מספר הטלפון לא תקין.';
    $changes = [];
    if ($name !== (string)$client['name'])   $changes[] = "שם: {$client['name']} > {$name}";
    if ($phone !== (string)$client['phone']) $changes[] = 'טלפון: ' . ($client['phone'] ?: 'ריק') . ' > ' . ($phone ?: 'ריק');
    if (!$changes) return null;
    $db->prepare("UPDATE clients SET name=?, phone=? WHERE id=?")->execute([$name, $phone, $client['id']]);
    notifyOwner($db, "לקוח עדכן פרטים: {$name}", "היי ניסים,\n\nעודכנו פרטים באזור האישי:\n" . implode("\n", $changes) . "\n");
    return null;
}

function emailTaken(PDO $db, string $email, int $clientId): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM clients WHERE LOWER(email)=? AND id<>?");
    $stmt->execute([mb_strtolower($email), $clientId]);
    return (bool)$stmt->fetchColumn();
}

/** המייל לא מתחלף כאן: רק נשלח קישור לכתובת החדשה, כדי ששגיאת הקלדה לא תנעל את הלקוח בחוץ */
function requestEmailChange(PDO $db, array $client, string $email): ?string {
    $id = (int)$client['id']; $email = trim($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) return 'כתובת המייל לא תקינה.';
    if (tooManyAttempts($db, ["portal-email:{$id}" => [5, 3600]])) return 'נשלחו יותר מדי קישורים. אפשר לנסות שוב בעוד שעה.';
    if (emailTaken($db, $email, $id)) return 'אי אפשר להשתמש בכתובת הזאת. אפשר לפנות אלינו ונעזור.';
    $token = bin2hex(random_bytes(32));
    $db->prepare("REPLACE INTO client_email_changes (client_id, new_email, token_hash, expires_at) VALUES (?,?,?,?)")
       ->execute([$id, $email, hash('sha256', $token), date('Y-m-d H:i:s', time() + 86400)]);
    $mail = portalMail($client['name'], 'אישור כתובת המייל החדשה', [
        'ביקשת להחליף את כתובת המייל שלך באזור האישי לכתובת הזאת. אחרי האישור היא תשמש גם לכניסה וגם לקבלת הדוחות. הקישור תקף ל-24 שעות.',
        'אם לא ביקשת את זה, אפשר להתעלם מהמייל.',
    ], 'לאישור הכתובת', PORTAL_URL . 'confirm-email.php?t=' . $token);
    return sendPortalMail($db, $email, $client['name'], 'אישור כתובת המייל החדשה בקורסילנד', $mail) ? null : 'המייל לא נשלח. אפשר לנסות שוב מאוחר יותר.';
}

function emailChangeByToken(PDO $db, string $token): ?array {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return null;
    $stmt = $db->prepare("SELECT e.*, c.name, c.email FROM client_email_changes e JOIN clients c ON c.id=e.client_id JOIN client_logins l ON l.client_id=c.id
                          WHERE e.token_hash=? AND e.expires_at > ? AND l.blocked=0");
    $stmt->execute([hash('sha256', $token), date('Y-m-d H:i:s')]);
    return $stmt->fetch() ?: null;
}

function confirmEmailChange(PDO $db, string $token): bool {
    $c = emailChangeByToken($db, $token);
    if (!$c || emailTaken($db, $c['new_email'], (int)$c['client_id'])) return false;
    $stmt = $db->prepare("DELETE FROM client_email_changes WHERE client_id=? AND token_hash=?");
    $stmt->execute([$c['client_id'], $c['token_hash']]);
    if ($stmt->rowCount() !== 1) return false;
    $db->prepare("UPDATE clients SET email=? WHERE id=?")->execute([$c['new_email'], $c['client_id']]);
    // קישור איפוס שכבר נשלח לכתובת הישנה מפסיק לעבוד
    $db->prepare("UPDATE client_logins SET token_hash=NULL, token_expires=NULL WHERE client_id=?")->execute([$c['client_id']]);
    sendPortalMail($db, $c['email'], $c['name'], 'כתובת המייל שלך בקורסילנד הוחלפה', portalMail($c['name'], 'כתובת המייל הוחלפה', [
        'כתובת המייל באזור האישי שלך הוחלפה, והכתובת הזאת כבר לא משמשת לכניסה ולקבלת דוחות.',
        'אם זה לא היה ביוזמתך, חשוב להשיב למייל הזה בהקדם.',
    ], 'לאזור האישי', PORTAL_URL));
    notifyOwner($db, "לקוח החליף מייל: {$c['name']}", "היי ניסים,\n\nכתובת המייל של {$c['name']} הוחלפה באזור האישי:\n{$c['email']} > {$c['new_email']}\n\nהדוחות הבאים יישלחו לכתובת החדשה.\n");
    return true;
}
