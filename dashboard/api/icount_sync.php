<?php
// סנכרון iCount — רץ בכל כניסה ורענון (?mode=recent), מכפתור "סנכרן", ומ-Cron יומי
// Cron: 0 3 * * * /usr/bin/php <public_html>/dashboard/api/icount_sync.php

define('CLI_RUN', php_sapi_name() === 'cli');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/icount.php';
require_once __DIR__ . '/../includes/functions.php';

if (!CLI_RUN) {
    startSession();
    if (!isLoggedIn()) {
        header('Content-Type: application/json');
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
    // משחררים את נעילת ה-session — אחרת כל לחיצה בדשבורד מחכה עד שהסנכרון נגמר
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
}

$recent = !CLI_RUN && ($_GET['mode'] ?? '') === 'recent';

try {
    if ($recent) {
        $db   = getDB();
        $last = getSetting($db, 'icount_last_sync');
        // רענונים צפופים לא מפציצים את iCount; גם מונע לולאת רענון אחרי עדכון
        if ($last && time() - strtotime($last) < 30) {
            echo json_encode(['success' => true, 'message' => 'מעודכן', 'changed' => 0, 'synced_at' => formatDateTime($last)]);
            exit;
        }
        // ה-Cron היומי לא רץ? משלימים סנכרון מלא מכאן, כדי לא להישאר עם חור
        $lastFull = getSetting($db, 'icount_last_full_sync');
        if (!$lastFull || time() - strtotime($lastFull) > 36 * 3600) $recent = false;
    }

    $icount = new ICountClient();
    $result = $icount->syncAllCourses('getDB', $recent);

    $now = date('Y-m-d H:i:s');
    setSetting(getDB(), 'icount_last_sync', $now);
    if (!$recent) setSetting(getDB(), 'icount_last_full_sync', $now);

    $msg = "סנכרון הושלם: {$result['inserted']} רכישות חדשות, {$result['updated']} עודכנו, "
         . "{$result['removed']} בוטלו, {$result['skipped']} ללא שינוי.";
    $esc = fn(array $xs) => htmlspecialchars(implode(', ', $xs), ENT_QUOTES, 'UTF-8');
    if (!empty($result['errors'])) {
        $msg .= ' שגיאות: ' . $esc($result['errors']);
    }
    if (!empty($result['diagnostics'])) {
        $d = $result['diagnostics'];
        // ההודעה נכנסת ל-innerHTML בדשבורד, והערכים מגיעים מ-iCount
        $msg .= " | אבחון: טווח {$d['range']}, נשלפו {$d['docs_fetched']} מסמכים מ-iCount,"
              . " {$d['docs_no_page_id']} בלי מזהה דף תשלום,"
              . " {$d['cancelled']} מבוטלים, {$d['refunds_fetched']} זיכויים"
              . " ({$d['refunds_unlinked']} בלי קישור לעסקה אחת)";
        if ($d['unmatched_page_ids']) {
            $msg .= ', דפי תשלום שלא מוגדרים בדשבורד: ' . $esc($d['unmatched_page_ids']);
        }
        $msg .= '. מזהים בקורסים: ' . ($esc($d['course_page_ids']) ?: 'אין');
        if ($d['docs_fetched'] === 0) {
            $msg .= '. שדות בתשובה: ' . $esc($d['response_keys']);
        }
    }

    if (CLI_RUN) {
        echo $msg . PHP_EOL;
    } else {
        echo json_encode([
            'success'   => true,
            'message'   => $msg,
            'changed'   => $result['inserted'] + $result['updated'] + $result['removed'],
            'synced_at' => formatDateTime($now),
            'data'      => $result,
        ]);
    }
} catch (Exception $e) {
    $msg = 'שגיאה בסנכרון: ' . $e->getMessage();
    if (CLI_RUN) {
        echo $msg . PHP_EOL;
        exit(1);
    } else {
        echo json_encode(['success' => false, 'message' => $msg]);
    }
}
