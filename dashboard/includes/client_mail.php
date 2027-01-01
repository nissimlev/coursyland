<?php
/**
 * המייל הרבעוני ללקוח (בעל הקורס): מכירות, עמלה, נטו והוראות לחשבונית.
 * כל השליחות עוברות כאן: כפתור "שלח", "שלח את כל הממתינים", דוגמה למנהל וה-Cron.
 */
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/mailer.php';

/** הכתובת לחשבוניות ולתשובות של לקוחות. ב-settings ולא בקוד, כי הריפו ציבורי. */
function invoiceEmail(PDO $db): string {
    $e = trim((string)getSetting($db, 'invoice_email'));
    return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : '';
}

function reportWithClient(PDO $db, int $reportId): ?array {
    $stmt = $db->prepare("SELECT * FROM reports WHERE id=?");
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();
    if (!$report) return null;
    $stmt = $db->prepare("SELECT * FROM clients WHERE id=?");
    $stmt->execute([$report['client_id']]);
    return ['report' => $report, 'client' => $stmt->fetch()];
}

/** נושא, HTML וטקסט פשוט. עיצוב inline בלבד ו-dir על כל תא, כי Gmail ו-Outlook מסירים CSS. */
function buildClientReportMail(array $report, array $client, array $purchases, string $invoiceEmail): array {
    $e     = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $money = fn($n) => '<span dir="ltr" style="white-space:nowrap;">' . formatMoney((float)$n) . '</span>';
    $rate  = (float)$report['commission_rate'];
    $rateT = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
    $q     = (int)$report['quarter_number'];
    $year  = (int)$report['year'];
    $from  = formatDate($report['period_start']);
    $to    = formatDate($report['period_end']);
    $font  = "font-family:Heebo,Arial,Helvetica,sans-serif;";
    $td    = "dir=\"rtl\" align=\"right\" style=\"{$font}padding:10px 8px;border-bottom:1px solid #eee9fb;font-size:14px;color:#1f2937;text-align:right;\"";
    $th    = "dir=\"rtl\" align=\"right\" style=\"{$font}padding:10px 8px;background:#ede9fe;color:#5b21b6;font-size:13px;font-weight:bold;text-align:right;\"";

    $rows = ''; $textRows = '';
    foreach ($purchases as $p) {
        $amount = (float)$p['amount'];
        $comm   = round($amount * $rate / 100, 2);
        $date   = formatDate($p['purchase_date']);
        $rows  .= "<tr><td {$td}>" . $e($p['buyer_name'] ?: 'ללא שם')
                . "<br><span style=\"font-size:12px;color:#6b7280;\">" . $e($p['course_name']) . " | <span dir=\"ltr\">{$date}</span></span></td>"
                . "<td {$td}>{$money($amount)}</td><td {$td}>{$money($comm)}</td><td {$td}><strong>{$money($amount - $comm)}</strong></td></tr>";
        $textRows .= ($p['buyer_name'] ?: 'ללא שם') . " ({$date}, {$p['course_name']}): הכנסה " . formatMoney($amount)
                . ', עמלה ' . formatMoney($comm) . ', נטו ' . formatMoney($amount - $comm) . "\n";
    }
    if ($rows === '') {
        $rows = "<tr><td {$td} colspan=\"4\">לא היו מכירות בתקופה זו.</td></tr>";
        $textRows = "לא היו מכירות בתקופה זו.\n";
    }
    $tot = str_replace('border-bottom:1px solid #eee9fb;', 'border-top:2px solid #7c3aed;font-weight:bold;', $td);

    $hasSales = (int)$report['total_sales'] > 0;
    $invoiceHtml = $invoiceText = '';
    if ($hasSales) {
        $p = "dir=\"rtl\" style=\"{$font}margin:0 0 10px;font-size:15px;line-height:1.7;color:#1f2937;text-align:right;\"";
        $invoiceHtml = "
        <table role=\"presentation\" dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"margin:24px 0;\"><tr>
          <td dir=\"rtl\" align=\"center\" style=\"{$font}background:#7c3aed;border-radius:12px;padding:20px;text-align:center;color:#ffffff;\">
            <div style=\"font-size:15px;\">הסכום להפקת חשבונית</div>
            <div style=\"font-size:32px;font-weight:bold;padding-top:4px;\">{$money($report['net_amount'])}</div>
          </td></tr></table>
        <p {$p}><strong>מה עושים עכשיו?</strong></p>
        <p {$p}>1. מפיקים חשבונית על הסכום הזה.</p>
        <p {$p}>2. שולחים את החשבונית יחד עם פרטי חשבון הבנק להעברה, למייל <a href=\"mailto:{$e($invoiceEmail)}\" style=\"color:#7c3aed;\"><span dir=\"ltr\">{$e($invoiceEmail)}</span></a>. אפשר פשוט להשיב למייל הזה.</p>
        <p {$p}>3. התשלום יועבר בתוך 14 ימי עסקים.</p>";
        $invoiceText = "\nהסכום להפקת חשבונית: " . formatMoney((float)$report['net_amount'])
            . "\n\nיש לשלוח את החשבונית יחד עם פרטי חשבון הבנק להעברה למייל: {$invoiceEmail}"
            . "\nהתשלום יועבר בתוך 14 ימי עסקים.\n";
    }

    $html = "<!DOCTYPE html>
<html dir=\"rtl\" lang=\"he\"><head><meta charset=\"UTF-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\"></head>
<body dir=\"rtl\" style=\"margin:0;padding:0;background:#f5f3ff;\">
<table role=\"presentation\" dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"background:#f5f3ff;\"><tr><td align=\"center\" style=\"padding:24px 12px;\">
  <table role=\"presentation\" dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"max-width:600px;background:#ffffff;border-radius:14px;\"><tr>
    <td dir=\"rtl\" align=\"right\" style=\"{$font}padding:28px 24px;text-align:right;color:#1f2937;\">
      <div dir=\"rtl\" style=\"font-size:20px;font-weight:bold;color:#7c3aed;text-align:right;\">קורסילנד</div>
      <h1 dir=\"rtl\" style=\"{$font}margin:16px 0 4px;font-size:22px;color:#1f2937;text-align:right;\">דוח מכירות לרבעון {$q} של {$year}</h1>
      <div dir=\"rtl\" style=\"font-size:14px;color:#6b7280;text-align:right;\">תקופת הדוח: <span dir=\"ltr\">{$from}</span> עד <span dir=\"ltr\">{$to}</span></div>
      <p dir=\"rtl\" style=\"{$font}margin:20px 0;font-size:15px;line-height:1.7;text-align:right;\">שלום {$e($client['name'])},<br>אלה המכירות שלך בתקופה הזאת.</p>
      <table dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"border-collapse:collapse;\">
        <tr><th {$th}>מי קנה</th><th {$th}>הכנסה</th><th {$th}>עמלה ({$rateT}%)</th><th {$th}>נטו</th></tr>
        {$rows}
        <tr><td {$tot}>סה\"כ ({$report['total_sales']})</td><td {$tot}>{$money($report['total_amount'])}</td><td {$tot}>{$money($report['commission_amount'])}</td><td {$tot}>{$money($report['net_amount'])}</td></tr>
      </table>{$invoiceHtml}
      <p dir=\"rtl\" style=\"{$font}margin:20px 0 0;font-size:14px;line-height:1.7;color:#6b7280;text-align:right;\">הדוח המלא מצורף כקובץ PDF.<br>לכל שאלה אפשר להשיב למייל הזה.</p>
      <p dir=\"rtl\" style=\"{$font}margin:16px 0 0;font-size:15px;line-height:1.7;text-align:right;\">תודה,<br>ניסים לוי, קורסילנד</p>
    </td></tr></table>
</td></tr></table></body></html>";

    $text = "שלום {$client['name']},\n\nדוח מכירות לרבעון {$q} של {$year}\nתקופת הדוח: {$from} עד {$to}\n\n{$textRows}"
        . "\nסה\"כ: הכנסה " . formatMoney((float)$report['total_amount']) . ', עמלה ' . formatMoney((float)$report['commission_amount'])
        . ', נטו ' . formatMoney((float)$report['net_amount']) . "\n{$invoiceText}\nתודה,\nניסים לוי, קורסילנד\n";

    return ['subject' => "דוח מכירות לרבעון {$q} של {$year}, קורסילנד", 'html' => $html, 'text' => $text];
}

/** רבעון בלי מכירות: תזכורת קצרה שהקורס קיים ועידוד לשווק, בלי טבלה, חשבונית או PDF */
function buildNoSalesMail(array $report, array $client, array $courses): array {
    $e    = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $q    = (int)$report['quarter_number'];
    $year = (int)$report['year'];
    $from = formatDate($report['period_start']);
    $to   = formatDate($report['period_end']);
    $many = count($courses) > 1;
    $font = "font-family:Heebo,Arial,Helvetica,sans-serif;";
    $p    = "dir=\"rtl\" style=\"{$font}margin:0 0 12px;font-size:15px;line-height:1.7;color:#1f2937;text-align:right;\"";

    $intro = 'ברבעון הזה לא נרשמו מכירות דרך קורסילנד, וזו הזדמנות טובה להתחיל את הרבעון החדש עם תנופה.';
    $ready = $many ? 'הקורסים שלך מוכנים ומחכים לתלמידים הבאים' : 'הקורס שלך מוכן ומחכה לתלמידים הבאים';
    $tips  = [
        'לפרסם השבוע פוסט או סטורי עם סיפור קצר מהתחום, ולצרף את הקישור לדף הקורס.',
        'לשלוח הודעה אישית לחמישה אנשים שהקורס יכול לעזור להם.',
        'לשתף המלצה של מי שכבר למד או עבד איתך.',
    ];
    $close = 'לפעמים פוסט אחד או הודעה אחת מספיקים כדי להביא את המכירה הבאה.';

    $tipsHtml = ''; $tipsText = '';
    foreach ($tips as $i => $t) {
        $tipsHtml .= "<p {$p}>" . ($i + 1) . ". {$t}</p>";
        $tipsText .= ($i + 1) . ". {$t}\n";
    }
    $names = implode('<br>', array_map($e, $courses));

    $html = "<!DOCTYPE html>
<html dir=\"rtl\" lang=\"he\"><head><meta charset=\"UTF-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\"></head>
<body dir=\"rtl\" style=\"margin:0;padding:0;background:#f5f3ff;\">
<table role=\"presentation\" dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"background:#f5f3ff;\"><tr><td align=\"center\" style=\"padding:24px 12px;\">
  <table role=\"presentation\" dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"max-width:600px;background:#ffffff;border-radius:14px;\"><tr>
    <td dir=\"rtl\" align=\"right\" style=\"{$font}padding:28px 24px;text-align:right;color:#1f2937;\">
      <div dir=\"rtl\" style=\"font-size:20px;font-weight:bold;color:#7c3aed;text-align:right;\">קורסילנד</div>
      <h1 dir=\"rtl\" style=\"{$font}margin:16px 0 4px;font-size:22px;color:#1f2937;text-align:right;\">סיכום רבעון {$q} של {$year}</h1>
      <div dir=\"rtl\" style=\"font-size:14px;color:#6b7280;text-align:right;\">תקופת הדוח: <span dir=\"ltr\">{$from}</span> עד <span dir=\"ltr\">{$to}</span></div>
      <p dir=\"rtl\" style=\"{$font}margin:20px 0;font-size:15px;line-height:1.7;text-align:right;\">שלום {$e($client['name'])},<br>{$intro}</p>
      <table role=\"presentation\" dir=\"rtl\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"margin:0 0 24px;\"><tr>
        <td dir=\"rtl\" align=\"center\" style=\"{$font}background:#7c3aed;border-radius:12px;padding:20px;text-align:center;color:#ffffff;\">
          <div style=\"font-size:15px;\">{$ready}</div>
          <div style=\"font-size:22px;line-height:1.4;font-weight:bold;padding-top:6px;\">{$names}</div>
        </td></tr></table>
      <p {$p}><strong>שלושה דברים קטנים שאפשר לעשות כבר השבוע:</strong></p>
      {$tipsHtml}
      <p {$p}>{$close}</p>
      <p dir=\"rtl\" style=\"{$font}margin:20px 0 0;font-size:14px;line-height:1.7;color:#6b7280;text-align:right;\">לכל שאלה אפשר להשיב למייל הזה.</p>
      <p dir=\"rtl\" style=\"{$font}margin:16px 0 0;font-size:15px;line-height:1.7;text-align:right;\">בהצלחה,<br>ניסים לוי, קורסילנד</p>
    </td></tr></table>
</td></tr></table></body></html>";

    $text = "שלום {$client['name']},\n\nסיכום רבעון {$q} של {$year}\nתקופת הדוח: {$from} עד {$to}\n\n{$intro}\n\n{$ready}:\n"
        . implode("\n", $courses) . "\n\nשלושה דברים קטנים שאפשר לעשות כבר השבוע:\n{$tipsText}\n{$close}\n\nלכל שאלה אפשר להשיב למייל הזה.\n\nבהצלחה,\nניסים לוי, קורסילנד\n";

    return ['subject' => ($many ? 'הקורסים שלך מחכים' : 'הקורס שלך מחכה') . " לתלמידים הבאים: סיכום רבעון {$q} של {$year}", 'html' => $html, 'text' => $text];
}

/**
 * שולח דוח אחד. $sampleTo = כתובת המנהל: שולח אליו דוגמה בלבד, הלקוח לא מקבל
 * כלום והדוח לא מסומן כנשלח. מחזיר הודעת שגיאה, או null כשהשליחה הצליחה.
 */
function sendClientReport(PDO $db, int $reportId, string $sampleTo = ''): ?string {
    $invoiceEmail = invoiceEmail($db);
    if ($invoiceEmail === '') return 'לא הוגדרה כתובת לחשבוניות בדף הדוחות.';

    $rc = reportWithClient($db, $reportId);
    if (!$rc || !$rc['client']) return 'הדוח לא נמצא.';

    try {
        // דוח שעוד לא יצא מתרענן, כדי שרשימת המכירות, הסכומים וה-PDF יהיו זהים
        if (!$rc['report']['sent_at'] && !$rc['report']['is_paid']) {
            generateQuarterReport($db, $rc['client'], (int)$rc['report']['year'], (int)$rc['report']['quarter_number']);
            $rc = reportWithClient($db, $reportId);
        }
        ['report' => $report, 'client' => $client] = $rc;
        $hasSales = (int)$report['total_sales'] > 0;
        if ($hasSales && (!$report['pdf_path'] || !is_file($report['pdf_path']))) return 'קובץ ה-PDF חסר. הפק את הדוח מחדש.';

        if ($hasSales) {
            $s    = clientSalesSummary($db, $client, $report['period_start'], $report['period_end']);
            $mail = buildClientReportMail($report, $client, $s['purchases'], $invoiceEmail);
        } else {
            $stmt = $db->prepare("SELECT name FROM courses WHERE client_id=? AND status='active' ORDER BY name");
            $stmt->execute([$client['id']]);
            $courses = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (!$courses) return 'אין מכירות ברבעון וגם אין ללקוח קורס פעיל.';
            $mail = buildNoSalesMail($report, $client, $courses);
        }
        $ok   = sendHtmlMail($sampleTo ?: $client['email'], $sampleTo ? '' : $client['name'],
            ($sampleTo ? 'דוגמה: ' : '') . $mail['subject'], $mail['html'], $mail['text'], $invoiceEmail, $hasSales ? $report['pdf_path'] : '');
    } catch (Throwable $e) {
        error_log('Client report mail failed: ' . $e->getMessage());
        return 'שגיאה בהכנת המייל.';
    }
    if (!$ok) return 'שרת המייל לא קיבל את ההודעה.';
    if (!$sampleTo) $db->prepare("UPDATE reports SET sent_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $reportId]);
    return null;
}

/**
 * שולח את כל הדוחות שמחכים ושולח למנהל סיכום למי יצא ולמי לא.
 * לקוח בלי מכירות מקבל תזכורת מעודדת (buildNoSalesMail). מי נכלל: pendingReportsWhere().
 */
function sendPendingReports(PDO $db, string $quarter = ''): array {
    $sql = "SELECT r.id, r.quarter, r.total_sales, r.net_amount, c.name, c.email FROM reports r JOIN clients c ON r.client_id=c.id
            WHERE " . pendingReportsWhere();
    $stmt = $db->prepare($sql . ($quarter ? " AND r.quarter=?" : '') . " ORDER BY c.name");
    $stmt->execute($quarter ? [$quarter] : []);

    $sent = []; $failed = [];
    foreach ($stmt->fetchAll() as $r) {
        $line  = "{$r['name']} ({$r['email']}), {$r['quarter']}, " . ($r['total_sales'] ? 'לתשלום ' . formatMoney((float)$r['net_amount']) : 'תזכורת, אין מכירות');
        $error = sendClientReport($db, (int)$r['id']);
        if ($error === null) $sent[] = $line; else $failed[] = "{$line}: {$error}";
    }
    if ($sent || $failed) {
        $list = fn(array $x) => $x ? '• ' . implode("\n• ", $x) : 'אין';
        notifyOwner($db, 'דוחות ללקוחות: ' . count($sent) . ' נשלחו, ' . count($failed) . ' נכשלו',
            "היי ניסים,\n\nנשלחו:\n{$list($sent)}\n\nנכשלו:\n{$list($failed)}\n\n"
            . "\"נשלח\" אומר שהשרת קיבל את המייל לשליחה. אם הכתובת שגויה, ההודעה יכולה לחזור מאוחר יותר.\n");
    }
    return ['sent' => $sent, 'failed' => $failed];
}
