<?php
/** From — GET /api/uptime.php (status, latency, uptime %, insiden) */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Database.php';
require_once dirname(__DIR__, 2) . '/src/Security.php';
require_once dirname(__DIR__, 2) . '/src/Session.php';
require_once dirname(__DIR__, 2) . '/src/Plans.php';
require_once dirname(__DIR__, 2) . '/src/Auth.php';
require_once dirname(__DIR__, 2) . '/src/Analytics.php';
require_once dirname(__DIR__, 2) . '/src/Uptime.php';
require_once dirname(__DIR__, 2) . '/src/ApiAuth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') api_error(405, 'Method tidak diizinkan.');
$user = \From\ApiAuth::user();
$ids = \From\Analytics::siteIdsForUser((int) $user['id'],
    isset($_GET['site_id']) && $_GET['site_id'] !== '' ? (int) $_GET['site_id'] : null);
if (!$ids) api_ok(['checks' => [], 'incidents' => [], 'uptime_30d' => 100.0]);
$in = implode(',', array_fill(0, count($ids), '?'));
$checks = \From\Database::all(
    "SELECT uc.*, s.domain FROM uptime_checks uc JOIN sites s ON s.id = uc.site_id
     WHERE uc.site_id IN ({$in}) ORDER BY uc.checked_at DESC LIMIT 60", $ids);
$incidents = \From\Database::all(
    "SELECT ui.*, s.domain FROM uptime_incidents ui JOIN sites s ON s.id = ui.site_id
     WHERE ui.site_id IN ({$in}) ORDER BY ui.started_at DESC LIMIT 20", $ids);
$uptime = [];
foreach ($ids as $sid) { $uptime[$sid] = \From\Uptime::uptimePercent((int) $sid, 30); }
api_ok(['checks' => $checks, 'incidents' => $incidents, 'uptime_30d' => $uptime]);
