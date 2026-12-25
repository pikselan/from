<?php

declare(strict_types=1);

/**
 * From — Audit History API (SEO Diagnostic Lite & Security Header/TLS Hygiene)
 * Endpoint: GET /api/audits.php?site_id=...&type=seo|security|all
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Response;
use From\Services\AuthService;
use From\Services\SecurityAuditService;
use From\Services\SeoAuditService;
use From\Services\SiteService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET') {
    Response::error('METHOD_NOT_ALLOWED', 'Endpoint /api/audits.php hanya menerima GET.', 405);
}

try {
    $user = AuthService::currentUser();
    if ($user === null) {
        $user = AuthService::authenticateReadOnlyApiKey()['user'] ?? null;
    }
    if ($user === null) {
        Response::error('UNAUTHORIZED', 'Autentikasi diperlukan.', 401);
    }

    $ownerId = (int) $user['tenant_owner_id'];
    $siteId = (int) ($_GET['site_id'] ?? 0);
    $type = strtolower(trim((string) ($_GET['type'] ?? 'all')));

    $site = $siteId > 0 ? SiteService::getOwnedSite($ownerId, $siteId) : null;
    if ($site === null) {
        $sites = SiteService::listSites($ownerId);
        $site = $sites[0] ?? null;
    }
    if ($site === null) {
        Response::json(['site' => null, 'seo' => [], 'security' => []]);
    }

    $sid = (int) $site['id'];
    $out = ['site' => $site];
    if ($type === 'seo' || $type === 'all') {
        $out['seo'] = SeoAuditService::getHistory($sid, 15);
    }
    if ($type === 'security' || $type === 'all') {
        $out['security'] = SecurityAuditService::getHistory($sid, 15);
    }
    Response::json($out);
} catch (\Throwable $e) {
    \From\Core\Logger::error('audits', 'Error in /api/audits.php', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Gagal memuat riwayat audit.', 500);
}
