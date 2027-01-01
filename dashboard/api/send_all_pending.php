<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/client_mail.php';

startSession();
header('Content-Type: application/json; charset=utf-8');
if (!isLoggedIn()) { http_response_code(401); echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'message' => 'Method Not Allowed']); exit; }
verifyCsrf();

@set_time_limit(300);
$r   = sendPendingReports(getDB());
$msg = 'נשלחו ' . count($r['sent']) . ' דוחות.';
if ($r['failed']) $msg .= ' נכשלו ' . count($r['failed']) . ': ' . htmlspecialchars(implode('; ', $r['failed']), ENT_QUOTES, 'UTF-8');
echo json_encode(['success' => !$r['failed'], 'message' => $msg]);
