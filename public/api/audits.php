<?php
/** From — GET /api/audits.php (riwayat SEO & security terbaru) */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Database.php';
require_once dirname(__DIR__, 2) . '/src/Security.php';
require_once dirname(__DIR__, 2) . '/src/Session.php';
require_once dirname(__DIR__, 2) . '/src/Plans.php';
require_once dirname(__DIR__, 2) . '/src/Auth.php';
require_once dirname(__DIR__, 2) . '/src/Analytics.php';
require_once dirname(__DIR__, 2) . '/src/ApiAuth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') api_error(405, 'Method tidak diizinkan.');
$user = \From\ApiAuth::user();
$ids = \From\Analytics::siteIdsForUser((int) $user['id'],
    isset($_GET['site_id']) && $_GET['site_id'] !== '' ? (int) $_GET['site_id'] : null);
$limit = max(1, min(50, (int) ($_GET['limit'] ?? 10)));
if (!$ids) api_ok(['seo' => [], 'security' => []]);
$in = implode(',', array_fill(0, count($ids), '?'));
$seo = \From\Database::all(
    "SELECT sa.*, s.domain FROM seo_audits sa JOIN sites s ON s.id = sa.site_id
     WHERE sa.site_id IN ({$in}) ORDER BY sa.checked_at DESC LIMIT {$limit}", $ids);
$sec = \From\Database::all(
    "SELECT sa.*, s.domain FROM security_audits sa JOIN sites s ON s.id = sa.site_id
     WHERE sa.site_id IN ({$in}) ORDER BY sa.checked_at DESC LIMIT {$limit}", $ids);
foreach ($seo as &$r) { $r['issues'] = json_decode((string) $r['issues_json'], true) ?: []; }
foreach ($sec as &$r) { $r['issues'] = json_decode((string) $r['issues_json'], true) ?: []; $r['headers'] = json_decode((string) $r['headers_json'], true) ?: []; }
api_ok(['seo' => $seo, 'security' => $sec]);
