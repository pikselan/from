<?php

declare(strict_types=1);

/**
 * From — Public Read-Only API v1
 * GET /api/v1-stats.php?range=7d|30d&site_id=123
 *
 * Autentikasi: header `Authorization: Bearer <api_key>` (paket Premium).
 * Endpoint hanya membaca data milik tenant pemilik API key.
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Response;
use From\Services\AnalyticsService;
use From\Services\AuthService;
use From\Services\SiteService;

$ctx = AuthService::authenticateReadOnlyApiKey();
if ($ctx === null) {
    Response::error('UNAUTHORIZED', 'API key tidak valid atau sudah dicabut.', 401);
}

$user = $ctx['user'];
$ownerId = (int) $user['tenant_owner_id'];
$sites = SiteService::listSites($ownerId);
if ($sites === []) {
    Response::json(['data' => [], 'meta' => ['sites' => 0]]);
}

$requestedSiteId = (int) ($_GET['site_id'] ?? 0);
$site = null;
foreach ($sites as $candidate) {
    if ($requestedSiteId > 0 && (int) $candidate['id'] === $requestedSiteId) {
        $site = $candidate;
        break;
    }
}
if ($site === null) {
    $site = $sites[0];
}

$range = in_array((string) ($_GET['range'] ?? '7d'), ['today', '7d', '30d'], true) ? (string) $_GET['range'] : '7d';
$plan = $user['billing']['plan'];
$tz = (string) ($site['timezone'] ?? 'Asia/Jakarta');
$resolved = AnalyticsService::resolveDateRange($range, null, null, $tz, (int) ($plan['retention_days'] ?? 14));
$trend = AnalyticsService::getDailyTrendForExport($site, $plan, $resolved['from'], $resolved['to']);

$totals = ['pageviews' => 0, 'unique_visitors' => 0, 'sessions' => 0];
foreach ($trend as $row) {
    $totals['pageviews'] += (int) $row['pageviews'];
    $totals['unique_visitors'] += (int) $row['unique_visitors'];
    $totals['sessions'] += (int) $row['sessions'];
}

Response::json([
    'data' => [
        'site' => ['id' => (int) $site['id'], 'domain' => (string) $site['domain']],
        'range' => ['label' => $range, 'from' => $resolved['from'], 'to' => $resolved['to'], 'timezone' => $tz],
        'totals' => $totals,
        'daily' => $trend,
    ],
    'meta' => [
        'api' => 'v1',
        'generated_at' => gmdate('c'),
        'read_only' => true,
    ],
]);
