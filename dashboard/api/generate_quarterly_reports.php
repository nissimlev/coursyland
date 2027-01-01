<?php
// הפקת דוחות אוטומטית לכל הלקוחות עבור הרבעון האחרון שהסתיים. Cron בלבד.
// Cron: 0 4 1-7 1,4,7,10 * /usr/bin/php <public_html>/dashboard/api/generate_quarterly_reports.php
//
// רץ בבוקר שאחרי סוף הרבעון, כדי לכלול את מכירות היום האחרון. הימים 2-7 הם
// ניסיון חוזר למקרה שהסנכרון נכשל; דוח שכבר הופק לא מופק שוב.
// הפקה בלבד — לא שולח מייל ללקוחות.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/icount.php';
require_once __DIR__ . '/../includes/reports.php';

// קודם סנכרון מלא. נכשל? לא מפיקים דוח על נתונים חסרים — ננסה שוב מחר.
try {
    $sync = (new ICountClient())->syncAllCourses('getDB');
    if (!empty($sync['errors'])) throw new RuntimeException(implode('; ', $sync['errors']));
} catch (Throwable $e) {
    echo 'הסנכרון נכשל, הדוחות לא הופקו: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}

$db  = getDB();
$now = date('Y-m-d H:i:s');
setSetting($db, 'icount_last_sync', $now);
setSetting($db, 'icount_last_full_sync', $now);

$last   = lastEndedQuarter();
$result = generateAllReports($db, $last['year'], $last['quarter'], true);
echo $result['message'] . PHP_EOL;
exit($result['errors'] ? 1 : 0);
