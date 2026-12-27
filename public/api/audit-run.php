<?php

declare(strict_types=1);

/**
 * From — On-Demand SEO Diagnostic Lite & Security Header/TLS Audit Trigger
 * Endpoint: POST /api/audit-run.php
 *
 * Enforces Hard Invariant #3 (SSRF guard) and plan limits (Free: 1x/day manual security/SEO audit).
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Database;
use From\Core\Response;
use From\Core\Security;
use From\Services\AuthService;
use From\Services\SecurityAuditService;
use From\Services\SeoAuditService;
use From\Services\SiteService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', 'Endpoint /api/audit-run.php hanya menerima POST.', 405);
}

try {
    $user = AuthService::requireApiUser();
    if ($user['team_role'] === 'viewer') {
        Response::error('FORBIDDEN', 'Role Viewer tidak diizinkan menjalankan audit manual.', 403);
    }

    $body = Response::requestBody();
    Security::requireCsrf(isset($body['_csrf']) ? (string) $body['_csrf'] : null);

    $ownerId = (int) $user['tenant_owner_id'];
    $plan = $user['billing']['plan'];
    $siteId = (int) ($body['site_id'] ?? 0);
    $type = strtolower(trim((string) ($body['type'] ?? 'seo')));

    if (!in_array($type, ['seo', 'security'], true)) {
        Response::error('INVALID_TYPE', 'Tipe audit harus seo atau security.', 400);
    }

    $site = SiteService::getOwnedSite($ownerId, $siteId);
    if ($site === null) {
        Response::error('SITE_NOT_FOUND', 'Domain tidak ditemukan pada akun Anda.', 404);
    }

    // Enforce Free plan manual audit limit: 1x/day manual security/SEO audit per spec
    $maxManualPerDay = (int) ($plan['security_manual_per_day'] ?? 1);
    $todayUtc = gmdate('Y-m-d');
    if ($type === 'seo') {
        $runsToday = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM seo_audits WHERE site_id = ? AND substr(checked_at, 1, 10) = ?',
            [$siteId, $todayUtc]
        );
    } else {
        $runsToday = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM security_audits WHERE site_id = ? AND substr(checked_at, 1, 10) = ?',
            [$siteId, $todayUtc]
        );
    }

    if ($runsToday >= $maxManualPerDay) {
        Response::error(
            'AUDIT_LIMIT_REACHED',
            "Batas audit manual harian tercapai ({$maxManualPerDay}x/hari untuk paket {$plan['name']}). Upgrade paket untuk audit lebih sering.",
            429,
            ['runs_today' => $runsToday, 'limit_per_day' => $maxManualPerDay]
        );
    }

    $result = $type === 'seo'
        ? SeoAuditService::auditSite($site)
        : SecurityAuditService::auditSite($site);

    Response::json([
        'type' => $type,
        'audit' => $result,
    ], 201);
} catch (\InvalidArgumentException $e) {
    Response::error('AUDIT_REJECTED', $e->getMessage(), 400);
} catch (\Throwable $e) {
    \From\Core\Logger::error('audit-run', 'Error in /api/audit-run.php', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Gagal menjalankan audit domain.', 500);
}
