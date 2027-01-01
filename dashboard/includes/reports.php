<?php
/**
 * הפקת דוחות רבעוניים — הלוגיקה היחידה, לשימוש ההפקה הידנית, "הפק לכולם" וה-Cron.
 * עד ינואר 2027 היו שני עותקים, וה-Cron חישב 5% עמלה גם לעוסק פטור.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/pdf.php';

/** מכירות, סיכום לפי קורס, עמלה ונטו של לקוח בתקופה. קריאה בלבד — לא שומר כלום. */
function clientSalesSummary(PDO $db, array $client, string $from, string $to): array {
    $stmt = $db->prepare("
        SELECT p.*, c.name AS course_name
        FROM purchases p
        JOIN courses c ON p.course_id = c.id
        WHERE c.client_id=? AND p.purchase_date BETWEEN ? AND ?
        ORDER BY p.purchase_date ASC
    ");
    $stmt->execute([$client['id'], $from . ' 00:00:00', $to . ' 23:59:59']);
    $purchases = $stmt->fetchAll();

    $breakdown = [];
    foreach ($purchases as $p) {
        $cn = $p['course_name'];
        $breakdown[$cn] ??= ['course_name' => $cn, 'count' => 0, 'total' => 0];
        $breakdown[$cn]['count']++;
        $breakdown[$cn]['total'] += $p['amount'];
    }

    $total = round((float)array_sum(array_column($purchases, 'amount')), 2);
    $rate  = subscriptionCommissionRate($client['subscription_type'] ?: 'authorized');
    $comm  = round($total * $rate / 100, 2);

    return [
        'purchases'  => $purchases,
        'breakdown'  => array_values($breakdown),
        'count'      => count($purchases),
        'total'      => $total,
        'rate'       => $rate,
        'commission' => $comm,
        'net'        => round($total - $comm, 2),
    ];
}

function quarterKey(int $year, int $q): string {
    return "{$year}-Q{$q}";
}

/** סימון "הדוח הזה נמחק בכוונה" — כדי שה-Cron לא יפיק אותו מחדש */
function reportDeletedKey(int $clientId, string $quarter): string {
    return "report_deleted_{$clientId}_{$quarter}";
}

/** הרבעון האחרון שהסתיים */
function lastEndedQuarter(): array {
    $cur = currentQuarter();
    return $cur['quarter'] === 1
        ? ['year' => $cur['year'] - 1, 'quarter' => 4]
        : ['year' => $cur['year'], 'quarter' => $cur['quarter'] - 1];
}

/**
 * תנאי SQL לדוחות שמחכים לשליחה ללקוח (הטבלה reports בכינוי r).
 * דוח בלי מכירות נשלח כתזכורת מעודדת, אבל רק על הרבעון האחרון שהסתיים ורק
 * למי שיש קורס פעיל ושהצטרף לפחות 30 יום לפני סוף הרבעון — אחרת "שלח את כל הממתינים" היה שולח תזכורות ישנות.
 */
function pendingReportsWhere(): string {
    $last = lastEndedQuarter();
    $q    = quarterKey($last['year'], $last['quarter']);
    $joinedBy = date('Y-m-d', strtotime(quarterDates($last['year'], $last['quarter'])['end'] . ' -30 days'));
    return "r.sent_at IS NULL AND r.is_paid=0 AND r.pdf_path IS NOT NULL AND (r.total_sales > 0 OR (r.quarter='{$q}'"
         . " AND EXISTS (SELECT 1 FROM courses ac WHERE ac.client_id=r.client_id AND ac.status='active')"
         . " AND EXISTS (SELECT 1 FROM clients jc WHERE jc.id=r.client_id AND jc.join_date <= '{$joinedBy}')))";
}

/** מפיק (או מרענן) דוח רבעוני אחד כולל PDF, ומחזיר את המזהה שלו */
function generateQuarterReport(PDO $db, array $client, int $year, int $q): int {
    $quarter = quarterKey($year, $q);
    $dates   = quarterDates($year, $q);
    $s       = clientSalesSummary($db, $client, $dates['start'], $dates['end']);

    $stmt = $db->prepare("SELECT id FROM reports WHERE client_id=? AND quarter=?");
    $stmt->execute([$client['id'], $quarter]);
    $reportId = (int)$stmt->fetchColumn();

    if ($reportId) {
        $db->prepare("UPDATE reports SET total_sales=?, total_amount=?, commission_rate=?, commission_amount=?, net_amount=?, period_start=?, period_end=? WHERE id=?")
           ->execute([$s['count'], $s['total'], $s['rate'], $s['commission'], $s['net'], $dates['start'], $dates['end'], $reportId]);
    } else {
        $db->prepare("INSERT INTO reports (client_id, quarter, year, quarter_number, period_start, period_end, total_sales, total_amount, commission_rate, commission_amount, net_amount) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
           ->execute([$client['id'], $quarter, $year, $q, $dates['start'], $dates['end'], $s['count'], $s['total'], $s['rate'], $s['commission'], $s['net']]);
        $reportId = (int)$db->lastInsertId();
    }

    $stmt = $db->prepare("SELECT * FROM reports WHERE id=?");
    $stmt->execute([$reportId]);
    $pdfPath = generateReportPDF($stmt->fetch(), $client, $s['breakdown'], $s['purchases']);
    $db->prepare("UPDATE reports SET pdf_path=? WHERE id=?")->execute([$pdfPath, $reportId]);

    deleteSetting($db, reportDeletedKey((int)$client['id'], $quarter));
    return $reportId;
}

/**
 * דוח לכל הלקוחות, גם למי שלא היו לו מכירות.
 * לא נוגע בדוח שכבר נשלח או שולם, ומדלג על לקוח שהצטרף אחרי סוף הרבעון.
 *
 * $auto (ה-Cron): לא מפיק מחדש דוח שנמחק בכוונה, ומרענן דוח קיים רק אם הוא
 * הופק לפני שהרבעון נגמר — אחרת היו חסרות בו המכירות האחרונות.
 */
function generateAllReports(PDO $db, int $year, int $q, bool $auto): array {
    $quarter = quarterKey($year, $q);
    $dates   = quarterDates($year, $q);
    $made = 0; $kept = 0; $errors = [];

    foreach ($db->query("SELECT * FROM clients ORDER BY name")->fetchAll() as $client) {
        if ($client['join_date'] > $dates['end']) continue;

        $stmt = $db->prepare("SELECT * FROM reports WHERE client_id=? AND quarter=?");
        $stmt->execute([$client['id'], $quarter]);
        $existing = $stmt->fetch();

        if ($existing && ($existing['sent_at'] || $existing['is_paid'])) { $kept++; continue; }
        if ($auto) {
            if (!$existing && getSetting($db, reportDeletedKey((int)$client['id'], $quarter)) !== null) continue;
            if ($existing && $existing['pdf_path'] && substr($existing['created_at'], 0, 10) > $dates['end']) { $kept++; continue; }
        }

        try {
            generateQuarterReport($db, $client, $year, $q);
            $made++;
        } catch (Throwable $e) {
            $errors[] = "{$client['name']}: " . $e->getMessage();
        }
    }

    $msg = "הופקו {$made} דוחות ל-{$quarter}.";
    if ($kept)   $msg .= " {$kept} דוחות קיימים נשארו ללא שינוי.";
    if ($errors) $msg .= ' שגיאות: ' . implode('; ', $errors);
    return ['made' => $made, 'kept' => $kept, 'errors' => $errors, 'message' => $msg];
}

/** כפתור מחיקה לדוח, עם אזהרה חזקה יותר לדוח שנשלח או שולם */
function deleteReportButton(array $r, string $returnUrl): string {
    $warn = 'למחוק את הדוח ' . $r['quarter'] . '? המחיקה סופית וכוללת את קובץ ה-PDF. המכירות עצמן לא יימחקו.';
    $state = array_filter([$r['sent_at'] ? 'נשלח ללקוח' : '', $r['is_paid'] ? 'סומן כשולם' : '']);
    if ($state) $warn = 'שים לב: הדוח הזה כבר ' . implode(' וגם ', $state) . '. ' . $warn;
    return '<form method="POST" action="/dashboard/api/delete_report.php" style="display:inline;">'
        . '<input type="hidden" name="csrf_token" value="' . csrfToken() . '">'
        . '<input type="hidden" name="report_id" value="' . (int)$r['id'] . '">'
        . '<input type="hidden" name="return_url" value="' . escape($returnUrl) . '">'
        . '<button type="submit" class="btn btn-sm" style="background:#fee2e2;color:#dc2626;border:none;" data-confirm="'
        . escape($warn) . '">מחק</button></form>';
}
