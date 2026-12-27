<?php

declare(strict_types=1);

/**
 * From — Uptime & Latency Monitor API
 * Endpoint: GET/POST /api/uptime.php
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Response;
use From\Core\Security;
use From\Core\SsrfGuard;
use From\Services\AuthService;
use From\Services\SiteService;
use From\Services\UptimeService;

$user = AuthService::requireApiUser();
$ownerId = (int) $user['tenant_owner_id'];
$plan = $user['billing']['plan'];
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    if ($method === 'GET') {
        $siteId = (int) ($_GET['site_id'] ?? 0);
        $site = $siteId > 0 ? SiteService::getOwnedSite($ownerId, $siteId) : null;
        if ($site === null) {
            $sites = SiteService::listSites($ownerId);
            $site = $sites[0] ?? null;
        }
        if ($site === null) {
            Response::json(['site' => null, 'uptime' => null]);
        }
        $summary = UptimeService::getSiteUptimeSummary((int) $site['id'], 30);
        Response::json([
            'site' => $site,
            'uptime' => $summary,
            'plan' => [
                'code' => $plan['code'],
                'name' => $plan['name'],
                'uptime_auto' => !empty($plan['uptime_auto']),
                'uptime_alerts' => !empty($plan['uptime_alerts']),
                'webhook_alerts' => !empty($plan['webhook_alerts']),
            ],
        ]);
    }

    if ($method !== 'POST') {
        Response::error('METHOD_NOT_ALLOWED', 'Metode HTTP tidak didukung.', 405);
    }

    $body = Response::requestBody();
    Security::requireCsrf(isset($body['_csrf']) ? (string) $body['_csrf'] : null);
    $action = (string) ($body['action'] ?? 'probe');
    $siteId = (int) ($body['site_id'] ?? 0);

    $site = SiteService::getOwnedSite($ownerId, $siteId);
    if ($site === null) {
        Response::error('SITE_NOT_FOUND', 'Domain tidak ditemukan pada akun Anda.', 404);
    }

    if ($action === 'configure') {
        if ($user['team_role'] === 'viewer') {
            Response::error('FORBIDDEN', 'Role Viewer tidak dapat mengubah pengaturan uptime.', 403);
        }
        $enabled = !empty($body['uptime_enabled']);
        $url = trim((string) ($body['uptime_url'] ?? ''));
        if ($url !== '') {
            $check = SsrfGuard::validateUrl($url, false);
            if (!$check['valid']) {
                Response::error('SSRF_BLOCKED', 'URL probe uptime tidak valid: ' . (string) $check['error'], 400);
            }
        }
        $threshold = max(1, min(5, (int) ($body['uptime_fail_threshold'] ?? 3)));
        SiteService::updateSite($ownerId, $siteId, [
            'uptime_enabled' => $enabled,
            'uptime_url' => $url,
            'uptime_fail_threshold' => $threshold,
        ]);
        $updated = SiteService::getOwnedSite($ownerId, $siteId);
        Response::json(['site' => $updated]);
    }

    if ($action === 'probe') {
        $probe = UptimeService::probeSite($site, $plan, false);
        $summary = UptimeService::getSiteUptimeSummary($siteId, 30);
        Response::json([
            'probe' => $probe,
            'uptime' => $summary,
        ]);
    }

    Response::error('INVALID_ACTION', 'Aksi uptime tidak dikenali.', 400);
} catch (\InvalidArgumentException $e) {
    Response::error('VALIDATION_ERROR', $e->getMessage(), 400);
} catch (\Throwable $e) {
    \From\Core\Logger::error('uptime', 'Error in /api/uptime.php', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Gagal memproses permintaan uptime.', 500);
}
