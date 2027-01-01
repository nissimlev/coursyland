<?php
// "צפה כלקוח": אותו מסך שהלקוח רואה, בסשן של המנהל. לא נפתח סשן בשם הלקוח.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/portal_view.php';
startSession();
requireLogin();
$db   = getDB();
$id   = (int)($_GET['id'] ?? 0);
$stmt = $db->prepare("SELECT * FROM clients WHERE id=?");
$stmt->execute([$id]);
$client = $stmt->fetch();
if (!$client) { http_response_code(404); die('לקוח לא נמצא.'); }
renderPortal($db, $client, $_GET, "/dashboard/clients/preview.php?id={$id}&", '/dashboard/api/download_pdf.php?id=', true);
