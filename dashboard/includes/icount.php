<?php
require_once __DIR__ . '/config_load.php';

class ICountClient {

    private string $apiKey;
    private string $baseUrl = 'https://api.icount.co.il/api/v3.php';

    public function __construct() {
        $this->apiKey = self::loadApiKey();
        if ($this->apiKey === '') {
            throw new RuntimeException(
                'מפתח iCount לא מוגדר בשרת. צור קובץ icount_login.txt לצד db_login.txt '
                . '(מחוץ ל-public_html) ובו שורה אחת: מפתח ה-API של iCount.'
            );
        }
    }

    /**
     * מפתח ה-API יושב בקובץ שמחוץ ל-public_html, לצד db_login.txt — מקום
     * שהדיפלוי לא נוגע בו. config.php כבר לא במעקב git ויכול לא להיות קיים
     * בשרת, ואז ICOUNT_API_KEY נשאר ריק (ברירת המחדל של config_load.php).
     */
    private static function loadApiKey(): string {
        $file = dirname(__DIR__, 3) . '/icount_login.txt';
        if (is_readable($file)) {
            $key = trim((string)file_get_contents($file));
            if ($key !== '') return $key;
        }
        return trim((string)ICOUNT_API_KEY);
    }

    private function request(string $endpoint, array $body = []): array {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $this->baseUrl . '/' . ltrim($endpoint, '/'),
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->apiKey,
                'Content-Type: application/json',
            ],
        ]);
        $response = curl_exec($ch);
        $err      = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($err) throw new RuntimeException("iCount cURL error: $err");
        $data = json_decode($response, true);
        if (!is_array($data)) throw new RuntimeException("iCount invalid JSON (HTTP $httpCode)");

        // חיפוש בלי תוצאות (שנה בלי מכירות, עמוד אחרי האחרון) חוזר מ-iCount
        // כ-status=false עם no_results_found. זו תשובה ריקה, לא כישלון.
        if (($data['reason'] ?? null) === 'no_results_found' && $httpCode < 400) {
            return ['status' => true, 'results_list' => []] + $data;
        }

        // iCount מחזיר status=false עם reason כשהבקשה נכשלה (מפתח שגוי, הרשאה וכו').
        // בלי הבדיקה הזו כישלון נראה כמו "אין עסקאות" והסנכרון מדווח הצלחה עם 0.
        if (($data['status'] ?? null) === false || $httpCode >= 400) {
            $reason = $data['reason'] ?? $data['error_description'] ?? $data['message'] ?? 'unknown error';
            throw new RuntimeException("iCount: $reason (HTTP $httpCode)");
        }
        return $data;
    }

    /**
     * שליפת עסקאות לפי טווח תאריכים עם paging
     */
    public function searchDocs(string $fromDate, string $toDate, string $doctype = 'invrec', int $offset = 0): array {
        return $this->request('doc/search', [
            'start_date'   => $fromDate,
            'end_date'     => $toDate,
            'doctype'      => $doctype,
            'detail_level' => 10,
            'max_results'  => 100,
            'limit'        => 100,
            'offset'       => $offset,
            'sort_field'   => 'dateissued',
            'sort_order'   => 'DESC',
        ]);
    }

    /** השנה הראשונה שממנה מושכים מכירות מ-iCount */
    private const SYNC_FIRST_YEAR = 2020;

    /** כמה ימים אחורה מושך הסנכרון המהיר (בכל כניסה ורענון) */
    private const RECENT_DAYS = 31;

    /**
     * כל המסמכים בטווח אחד, עם paging — ממשיכים כל עוד חוזר עמוד מלא,
     * בלי להסתמך על מונה הסה"כ של iCount. התקרה רק נגד לולאה אינסופית.
     */
    private function fetchAllDocs(string $fromDate, string $toDate, array &$firstResponseKeys, string $doctype = 'invrec'): array {
        $pageSize = 100;
        $maxPages = 500; // 50,000 מסמכים לשנה
        $offset   = 0;
        $docs     = [];
        $lastBatchKey = null;
        for ($page = 0; $page < $maxPages; $page++) {
            $data = $this->searchDocs($fromDate, $toDate, $doctype, $offset);
            if (!$firstResponseKeys) $firstResponseKeys = array_keys($data);
            $batch = $data['results_list'] ?? [];
            if (empty($batch)) break;

            // אם iCount מתעלם מ-offset, אותו עמוד יחזור שוב ושוב — עוצרים
            $batchKey = ($batch[0]['docnum'] ?? '') . '|' . count($batch);
            if ($batchKey === $lastBatchKey) break;
            $lastBatchKey = $batchKey;

            $docs = array_merge($docs, $batch);
            if (count($batch) < $pageSize) break;
            $offset += $pageSize;
        }
        return $docs;
    }

    /**
     * לפעמים דף התשלום מדביק את תוויות השדות לשם: "∗ שםישראלה ∗ שם ישראלימשפחה".
     * מנקים רק את התבנית המדויקת הזאת; כל שם אחר נשאר כמו שהוא.
     */
    public static function cleanBuyerName(string $name): string {
        $name = trim($name);
        if (preg_match('/^[∗*]\s*שם\s*(?:פרטי\s*)?(.+?)\s*[∗*]\s*שם\s*(.+?)\s*משפחה$/u', $name, $m)) {
            return $m[1] . ' ' . $m[2];
        }
        return $name;
    }

    /** דגל של iCount יכול להגיע כ-true, כ-1 או כ-"1" */
    private static function flag(mixed $v): bool {
        return in_array(strtolower(trim((string)(is_scalar($v) ? $v : ''))), ['1', 'true', 'yes'], true);
    }

    /**
     * מספרי חשבוניות-קבלה (invrec) שמסמך זיכוי מבוסס עליהן.
     * עובר על based_on לעומק, כי המבנה שלו לא קבוע (מסמך אחד או רשימה).
     */
    private static function basedOnInvrecs(mixed $node): array {
        if (!is_array($node)) return [];
        $found = [];
        if (($node['doctype'] ?? null) === 'invrec' && !empty($node['docnum'])) {
            $found[] = (string)$node['docnum'];
        }
        foreach ($node as $child) $found = array_merge($found, self::basedOnInvrecs($child));
        return array_values(array_unique($found));
    }

    /** מבנה של ערך בלי התוכן שלו (שמות שדות וסוגים; ערך רק ל-doctype) — לאבחון בלבד */
    private static function shape(mixed $v): mixed {
        if (!is_array($v)) return get_debug_type($v);
        $out = [];
        foreach ($v as $k => $x) $out[$k] = $k === 'doctype' && is_string($x) ? $x : self::shape($x);
        return $out;
    }

    /**
     * סנכרון כל הקורסים. נספרות רק מכירות מדפי תשלום שהוגדרו לקורס בדשבורד —
     * זה מכוון: בחשבון ה-iCount יש גם מכירות שלא שייכות לקורסילנד.
     *
     * $recentOnly — רק RECENT_DAYS הימים האחרונים. מהיר, רץ בכל כניסה ורענון.
     * בלי זה — כל ההיסטוריה, פעם ביום ב-Cron.
     *
     * ביטולים: עסקה שסומנה is_cancelled נמחקת מ-purchases, וזיכוי (refund)
     * שמבוסס על עסקה מופחת מהסכום שלה. זיכוי תמיד מאוחר מהעסקה, ולכן גם
     * הסנכרון המהיר רואה כל זיכוי של עסקה שנמצאת בטווח שלו.
     *
     * $connect נקרא רק אחרי המשיכה מ-iCount. המשיכה של כל ההיסטוריה ארוכה,
     * וחיבור שנפתח לפניה ועמד בטל נסגר ע"י MySQL ("server has gone away").
     */
    public function syncAllCourses(callable $connect, bool $recentOnly = false): array {
        $toDate = date('Y-m-d');

        // היסטוריה מלאה מתחלקת לשנים — חיפוש אחד על טווח של שנים רבות עלול
        // להיחסם או להיחתך ב-iCount. משיכה חוזרת בטוחה: המזהה ייחודי.
        $ranges = [];
        if ($recentOnly) {
            $ranges[] = [date('Y-m-d', strtotime('-' . self::RECENT_DAYS . ' days')), $toDate];
        } else {
            $lastYear = (int)date('Y');
            for ($year = $lastYear; $year >= self::SYNC_FIRST_YEAR; $year--) {
                $ranges[] = ["$year-01-01", $year === $lastYear ? $toDate : "$year-12-31"];
            }
        }
        $fromDate = end($ranges)[0];

        // משיכה מלאה יכולה לקחת יותר מ-30 השניות של ברירת המחדל
        @set_time_limit(300);

        $inserted = 0;
        $updated  = 0;
        $removed  = 0;
        $skipped  = 0;
        $errors   = [];
        $allDocs  = [];
        $refunds  = [];
        $refundsOk = true;
        $firstResponseKeys = [];

        foreach ($ranges as [$from, $to]) {
            $allDocs = array_merge($allDocs, $this->fetchAllDocs($from, $to, $firstResponseKeys));
        }
        try {
            foreach ($ranges as [$from, $to]) {
                $refunds = array_merge($refunds, $this->fetchAllDocs($from, $to, $firstResponseKeys, 'refund'));
            }
        } catch (RuntimeException $e) {
            // בלי הזיכויים אסור לעדכן סכומים קיימים — זה היה מבטל זיכוי שכבר נרשם
            $refundsOk = false;
            $errors[]  = 'משיכת זיכויים נכשלה: ' . $e->getMessage();
        }

        $refundByDoc     = [];
        $refundsUnlinked = 0;
        foreach ($refunds as $r) {
            if (self::flag($r['is_cancelled'] ?? null)) continue;
            $targets = self::basedOnInvrecs($r['based_on'] ?? null);
            // זיכוי על כמה עסקאות יחד — אי אפשר לדעת איך הסכום מתחלק
            if (count($targets) !== 1) { $refundsUnlinked++; continue; }
            $refundByDoc[$targets[0]] = ($refundByDoc[$targets[0]] ?? 0) + abs((float)($r['totalwithvat'] ?? 0));
        }

        $db = $connect();

        // כל הקורסים, גם לא פעילים — מכירות עבר של קורס שהושבת עדיין שייכות לדוחות
        $courses = $db->query("SELECT * FROM courses")->fetchAll(\PDO::FETCH_ASSOC);
        if (empty($courses)) return ['inserted' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => 0, 'errors' => ['אין קורסים']];

        // בנה מפה של payment_page_id → course
        $courseByPageId = [];
        foreach ($courses as $course) {
            $courseByPageId[$course['icount_payment_page_id']] = $course;
        }

        // מוני אבחון — כדי ש"0 רכישות" יגיד איפה העסקאות נפלו
        $noPageId         = 0;
        $cancelled        = 0;
        $unmatchedPageIds = [];

        $update = $refundsOk
            ? 'ON DUPLICATE KEY UPDATE amount = VALUES(amount), buyer_email = VALUES(buyer_email), buyer_name = VALUES(buyer_name)'
            : 'ON DUPLICATE KEY UPDATE buyer_email = VALUES(buyer_email), buyer_name = VALUES(buyer_name)';
        $upsert = $db->prepare("
            INSERT INTO purchases
                (course_id, icount_transaction_id, buyer_name, buyer_email, amount, purchase_date)
            VALUES (?, ?, ?, ?, ?, ?)
            $update
        ");
        $delete = $db->prepare("DELETE FROM purchases WHERE icount_transaction_id = ?");

        // כנס כל עסקה לפי cc_page_id
        foreach ($allDocs as $tx) {
            // שלוף את ה-cc_page_id מתוך custom
            $pageId = $tx['custom']['cc_page_id'] ?? null;

            // אם אין cc_page_id — דלג
            if (!$pageId) { $noPageId++; continue; }

            // מצא את הקורס המתאים
            if (!isset($courseByPageId[$pageId])) { $unmatchedPageIds[(string)$pageId] = true; continue; }

            $docnum = (string)($tx['docnum'] ?? '');
            if ($docnum === '') continue;
            $uniqueId = 'invrec_' . $docnum;

            $course = $courseByPageId[$pageId];
            $gross  = (float)($tx['totalwithvat'] ?? $tx['paid'] ?? 0);
            $amount = round($gross - ($refundByDoc[$docnum] ?? 0), 2);

            $isCancelled = self::flag($tx['is_cancelled'] ?? null);
            if ($isCancelled || ($gross > 0 && $amount <= 0)) {
                $cancelled++;
                $delete->execute([$uniqueId]);
                $removed += $delete->rowCount();
                continue;
            }
            if ($amount <= 0) continue;

            $buyerName  = self::cleanBuyerName((string)($tx['client_name'] ?? ''));
            $buyerEmail = $tx['client_email'] ?? $tx['email'] ?? '';
            $txDate     = $tx['dateissued'] ?? date('Y-m-d');

            $upsert->execute([$course['id'], $uniqueId, $buyerName, $buyerEmail, $amount, $txDate]);

            // MySQL: 1 = נוספה, 2 = עודכנה, 0 = ללא שינוי
            match ($upsert->rowCount()) {
                1       => $inserted++,
                2       => $updated++,
                default => $skipped++,
            };
        }

        $diagnostics = [
            'range'              => "$fromDate..$toDate",
            'docs_fetched'       => count($allDocs),
            'docs_no_page_id'    => $noPageId,
            'cancelled'          => $cancelled,
            'refunds_fetched'    => count($refunds),
            'refunds_unlinked'   => $refundsUnlinked,
            'refund_shapes'      => array_map(fn($r) => [
                'based_on' => self::shape($r['based_on'] ?? null),
                'based_on_this' => self::shape($r['based_on_this'] ?? null),
                'invoice_reference_number' => self::shape($r['invoice_reference_number'] ?? null),
                'custom' => self::shape($r['custom'] ?? null),
            ], array_slice($refunds, 0, 3)),
            'unmatched_page_ids' => array_slice(array_keys($unmatchedPageIds), 0, 10),
            'course_page_ids'    => array_map('strval', array_keys($courseByPageId)),
            // מבנה בלבד (שמות שדות), בלי ערכים — כדי לאתר איפה iCount שם את מזהה דף התשלום
            'response_keys'      => $firstResponseKeys,
            'doc_keys'           => $allDocs ? array_keys($allDocs[0]) : [],
        ];

        return compact('inserted', 'updated', 'removed', 'skipped', 'errors', 'diagnostics');
    }
}
