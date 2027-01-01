<?php
require_once __DIR__ . '/_page.php';
require_once __DIR__ . '/../dashboard/includes/portal_view.php';
startPortalSession();
$db = getDB();
ensurePortalSchema($db);
renderPortal($db, requirePortalClient($db), $_GET, '/portal/?', '/portal/report.php?id=', false);
