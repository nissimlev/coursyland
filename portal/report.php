<?php
// PDF של דוח, רק אם הוא שייך ללקוח המחובר וכבר נשלח אליו
require_once __DIR__ . '/_page.php';
require_once __DIR__ . '/../dashboard/includes/portal_view.php';
startPortalSession();
$db = getDB();
ensurePortalSchema($db);
$client = requirePortalClient($db);
$stmt = $db->prepare("SELECT pdf_path, quarter FROM reports WHERE id=? AND " . PORTAL_REPORTS_WHERE);
$stmt->execute([(int)($_GET['id'] ?? 0), $client['id']]);
$r = $stmt->fetch();
if (!$r || !is_file($r['pdf_path'])) { http_response_code(404); die('הדוח לא נמצא.'); }
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="coursyland_' . $r['quarter'] . '.pdf"');
header('Content-Length: ' . filesize($r['pdf_path']));
readfile($r['pdf_path']);
