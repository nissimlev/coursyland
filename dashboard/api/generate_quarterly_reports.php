<?php
// הפקת דוחות אוטומטית לכל הלקוחות עבור הרבעון האחרון שהסתיים. Cron בלבד.
// Cron: 0 4 1-7 1,4,7,10 * /usr/bin/php <public_html>/dashboard/api/generate_quarterly_reports.php
//
// רץ בבוקר שאחרי סוף הרבעון, כדי לכלול את מכירות היום האחרון. הימים 2-7 הם
// ניסיון חוזר למקרה שהסנכרון נכשל; דוח שכבר הופק לא מופק שוב.
// אחרי הפקה (או כישלון) נשלח מייל למנהל. ללקוחות נשלח מהיום ה-4 בחודש,
// רק אם הדלקת את השליחה האוטומטית בדף הדוחות (auto_send_clients).

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/icount.php';
require_once __DIR__ . '/../includes/reports.php';
require_once __DIR__ . '/../includes/client_mail.php';

// קודם סנכרון מלא. נכשל? לא מפיקים דוח על נתונים חסרים — ננסה שוב מחר.
try {
    $sync = (new ICountClient())->syncAllCourses('getDB');
    if (!empty($sync['errors'])) throw new RuntimeException(implode('; ', $sync['errors']));
} catch (Throwable $e) {
    $msg = 'הסנכרון עם iCount נכשל, והדוחות הרבעוניים לא הופקו: ' . $e->getMessage();
    echo $msg . PHP_EOL;
    $retry = (int)date('j') < 7 ? 'יהיה ניסיון נוסף מחר בבוקר.' : 'זה היה הניסיון האחרון. אפשר להפיק ידנית מהדשבורד.';
    notifyOwner(getDB(), 'הפקת הדוחות הרבעוניים נכשלה', "היי ניסים,\n\n{$msg}\n\n{$retry}\n");
    exit(1);
}

$db  = getDB();
$now = date('Y-m-d H:i:s');
setSetting($db, 'icount_last_sync', $now);
setSetting($db, 'icount_last_full_sync', $now);

$last   = lastEndedQuarter();
$result = generateAllReports($db, $last['year'], $last['quarter'], true);
echo $result['message'] . PHP_EOL;

// רק כשמשהו קרה: בימים 2-7 אין בדרך כלל מה להפיק, ואז לא שולחים
if ($result['made'] || $result['errors']) {
    $quarter = quarterKey($last['year'], $last['quarter']);
    $sent = notifyOwner($db, "הדוחות הרבעוניים מוכנים: {$quarter}", buildOwnerReportBody($db, $quarter, $result['message']));
    echo ($sent ? 'נשלח מייל למנהל.' : 'המייל למנהל לא נשלח.') . PHP_EOL;
}

// 3 ימים אחרי ההפקה, כדי שיהיה זמן לעבור על הסיכום. הימים הבאים = ניסיון חוזר למי שנכשל.
if (getSetting($db, 'auto_send_clients') === '1' && (int)date('j') >= 4) {
    $r = sendPendingReports($db, quarterKey($last['year'], $last['quarter']));
    echo 'ללקוחות: נשלחו ' . count($r['sent']) . ', נכשלו ' . count($r['failed']) . PHP_EOL;
}
exit($result['errors'] ? 1 : 0);
