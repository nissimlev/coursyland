<?php
// בדיקת חיבור ל-Brevo: מתחבר ומזדהה בלבד, לא שולח מייל
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';

startSession();
header('Content-Type: application/json; charset=utf-8');
if (!isLoggedIn()) { http_response_code(401); echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit; }
session_write_close();

echo json_encode(checkMailConnection());
