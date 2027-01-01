<?php
require_once __DIR__ . '/_page.php';
startPortalSession();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('/portal/');
verifyCsrf();
$_SESSION = [];
session_destroy();
redirect('/portal/login.php');
