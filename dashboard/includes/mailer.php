<?php
// שליחת מייל עם PHPMailer
// התקנה: composer require phpmailer/phpmailer

require_once __DIR__ . '/config_load.php';
require_once __DIR__ . '/functions.php';

$autoloadPaths = [
    __DIR__ . '/../../vendor/autoload.php',
    __DIR__ . '/../vendor/autoload.php',
];
foreach ($autoloadPaths as $path) {
    if (file_exists($path)) { require_once $path; break; }
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception as MailException;

/**
 * פרטי SMTP (Amazon SES, Brevo או כל ספק אחר), מקובץ שמחוץ ל-public_html, לצד
 * db_login.txt. הריפו ציבורי — הפרטים לא נכנסים לקוד ולא ל-git.
 *
 * מבנה mail_login.txt, שורה לכל שדה:
 *   1. שרת, למשל email-smtp.eu-central-1.amazonaws.com
 *   2. שם משתמש SMTP
 *   3. סיסמת SMTP
 *   4. כתובת השולח (מאומתת אצל הספק)
 *
 * בלי הקובץ — נפילה לקבועי Brevo של config.php. null = אין פרטים.
 */
function smtpCredentials(): ?array {
    $file = dirname(__DIR__, 3) . '/mail_login.txt';
    if (is_readable($file)) {
        $lines = array_map('trim', file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        if (count($lines) >= 4 && !in_array('', array_slice($lines, 0, 4), true)) {
            return ['host' => $lines[0], 'user' => $lines[1], 'pass' => $lines[2], 'from' => $lines[3]];
        }
    }
    if (BREVO_SMTP_LOGIN !== '' && BREVO_SMTP_KEY !== '' && GMAIL_USER !== '') {
        return ['host' => 'smtp-relay.brevo.com', 'user' => BREVO_SMTP_LOGIN, 'pass' => BREVO_SMTP_KEY, 'from' => GMAIL_USER];
    }
    return null;
}

/** PHPMailer שמוגדר מול ספק ה-SMTP, או null אם אין פרטים בשרת */
function smtpMailer(): ?PHPMailer {
    $c = smtpCredentials();
    if (!$c) return null;
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host       = $c['host'];
    $mail->SMTPAuth   = true;
    $mail->Username   = $c['user'];
    $mail->Password   = $c['pass'];
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = 587;
    $mail->Timeout    = 20;
    $mail->CharSet    = 'UTF-8';
    $mail->setFrom($c['from'], MAIL_FROM_NAME);
    return $mail;
}

function sendReportEmail(string $toEmail, string $toName, string $subject, string $body, string $pdfPath): bool {
    try {
        $mail = smtpMailer();
        if (!$mail) return false;
        $mail->addAddress($toEmail, $toName);

        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->isHTML(false);

        if ($pdfPath && file_exists($pdfPath)) {
            $mail->addAttachment($pdfPath, basename($pdfPath));
        }

        $mail->send();
        return true;
    } catch (MailException $e) {
        error_log('Report mail failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * מייל למנהל (לא ללקוחות). הכתובת ב-settings תחת notify_email.
 * בלי פרטי SMTP — דרך mail() של Hostinger, שה-SPF של הדומיין כולל אותו.
 */
function notifyOwner(PDO $db, string $subject, string $body): bool {
    $to = trim((string)getSetting($db, 'notify_email'));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    try {
        $mail = smtpMailer();
        if (!$mail) {
            $mail = new PHPMailer(true);
            $mail->CharSet = 'UTF-8';
            $mail->isMail();
            $mail->setFrom('no-reply@coursyland.com', 'CoursyLand', true);
        }
        $mail->addAddress($to);
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->isHTML(false);
        $mail->send();
        return true;
    } catch (MailException $e) {
        error_log('Owner mail failed: ' . $e->getMessage());
        return false;
    }
}

/** סיכום הדוחות של רבעון, לגוף המייל למנהל */
function buildOwnerReportBody(PDO $db, string $quarter, string $resultMessage): string {
    $stmt = $db->prepare("SELECT r.*, c.name AS client_name FROM reports r JOIN clients c ON r.client_id=c.id WHERE r.quarter=? ORDER BY r.net_amount DESC, c.name");
    $stmt->execute([$quarter]);
    $lines = []; $net = 0;
    foreach ($stmt->fetchAll() as $r) {
        $lines[] = "• {$r['client_name']}: {$r['total_sales']} מכירות, " . formatMoney((float)$r['total_amount'])
                 . ', לתשלום ' . formatMoney((float)$r['net_amount']);
        $net += (float)$r['net_amount'];
    }
    return "היי ניסים,\n\n{$resultMessage}\n\n" . implode("\n", $lines)
        . "\n\nסה\"כ לתשלום לבעלי הקורסים: " . formatMoney($net)
        . "\n\nלכל הדוחות: https://coursyland.com/dashboard/reports/list.php?quarter={$quarter}\n";
}

/** האם אפשר להתחבר לספק המייל עם הפרטים שבשרת. לא שולח כלום ולא חושף את הפרטים. */
function checkMailConnection(): array {
    try {
        $mail = smtpMailer();
        if (!$mail) return ['success' => false, 'message' => 'שליחה ללקוחות לא מוגדרת: אין בשרת פרטי SMTP (הקובץ mail_login.txt חסר או חלקי).'];
        $host = htmlspecialchars($mail->Host, ENT_QUOTES, 'UTF-8');
        $mail->smtpConnect();
        $mail->smtpClose();
        return ['success' => true, 'message' => "החיבור ל-{$host} תקין והפרטים התקבלו. לא נשלח מייל."];
    } catch (MailException $e) {
        error_log('Mail check failed: ' . $e->getMessage());
        return ['success' => false, 'message' => 'החיבור לספק המייל נכשל. הפרטים בשרת שגויים או שהשירות לא זמין.'];
    }
}

function buildReportEmailBody(array $report, array $client): string {
    $q      = $report['quarter'];
    $net    = '₪' . number_format((float)$report['net_amount'], 2, '.', ',');
    $sales  = $report['total_sales'];
    $name   = $client['name'];

    return <<<TXT
שלום {$name},

מצורף דוח המכירות שלך ל-{$q}.

סיכום קצר:
• סה"כ מכירות: {$sales} עסקאות
• לתשלום נטו: {$net}

הדוח המלא עם פירוט כל הרכישות מצורף כקובץ PDF.

━━━━━━━━━━━━━━━━━━━━━━━━━━
הוראות תשלום:
1. אנא שלח/י חשבונית על הסכום הנ"ל למייל: payments@coursyland.com
2. התשלום יועבר תוך 10 ימי עסקים מרגע קבלת החשבונית.
━━━━━━━━━━━━━━━━━━━━━━━━━━

בכל שאלה אני זמין,
ניסים לוי
CoursyLand | 054-5409021
TXT;
}
