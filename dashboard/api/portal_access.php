<?php
// גישת לקוח לאזור האישי: הזמנה, דוגמה למנהל, חסימה וביטול חסימה
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/client_auth.php';
startSession();
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); die('Method Not Allowed'); }
verifyCsrf();

$db = getDB();
ensurePortalSchema($db);
$id   = (int)($_POST['client_id'] ?? 0);
$stmt = $db->prepare("SELECT * FROM clients WHERE id=?");
$stmt->execute([$id]);
$client = $stmt->fetch();
if (!$client) { http_response_code(404); die('לקוח לא נמצא.'); }

switch ($_POST['action'] ?? '') {
    case 'invite':
        $error = inviteClient($db, $client);
        flashMessage($error ? 'error' : 'success', $error ?: "ההזמנה נשלחה ל-{$client['email']}.");
        break;
    case 'sample':
        $to = trim((string)getSetting($db, 'notify_email'));
        $ok = filter_var($to, FILTER_VALIDATE_EMAIL)
            && sendPortalMail($db, $to, '', 'דוגמה: האזור האישי שלך בקורסילנד', inviteMail($client['name'], PORTAL_URL . 'login.php'));
        flashMessage($ok ? 'success' : 'error', $ok ? "הדוגמה נשלחה אליך ל-{$to}. הלקוח לא קיבל כלום." : 'הדוגמה לא נשלחה. בדוק את הכתובת שלך בדף הדוחות.');
        break;
    case 'block':
        // ביטול הקישור והעלאת הגרסה מנתקים גם סשן פתוח וגם הזמנה שלא נוצלה
        $db->prepare("UPDATE client_logins SET blocked=1, token_hash=NULL, token_expires=NULL, session_version=session_version+1 WHERE client_id=?")->execute([$id]);
        flashMessage('success', 'הגישה נחסמה, והלקוח נותק.');
        break;
    case 'unblock':
        $db->prepare("UPDATE client_logins SET blocked=0 WHERE client_id=?")->execute([$id]);
        flashMessage('success', 'החסימה בוטלה.');
        break;
}
redirect("/dashboard/clients/view.php?id={$id}");
