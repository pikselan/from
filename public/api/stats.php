<?php

declare(strict_types=1);

/**
 * From — Analytics Stats API
 * Endpoint: GET /api/stats.php
 *
 * Supports 3 read-only auth modes:
 *   1. Logged-in dashboard session (AuthService::currentUser)
 *   2. Premium Read-Only API Key: Authorization: Bearer from_ro_...
 *   3. Public Read-Only Share Link: ?share_token=...
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Database;
use From\Core\Response;
use From\Services\AnalyticsService;
use From\Services\AuthService;
use From\Services\SiteService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET') {
    Response::error('METHOD_NOT_ALLOWED', 'Endpoint /api/stats.php hanya mendukung GET.', 405);
}

try {
    $range = (string) ($_GET['range'] ?? '7d');
    $from = isset($_GET['from']) ? (string) $_GET['from'] : null;
    $to = isset($_GET['to']) ? (string) $_GET['to'] : null;
    $shareToken = trim((string) ($_GET['share_token'] ?? ''));
    $requestedSiteId = (int) ($_GET['site_id'] ?? 0);

    // Mode 1: Share link token (public read-only)
    if ($shareToken !== '') {
        $share = SiteService::getShareByToken($shareToken);
        if ($share === null) {
            Response::error('SHARE_NOT_FOUND', 'Tautan share tidak ditemukan atau sudah dinonaktifkan.', 404);
        }
        $analytics = AnalyticsService::getSiteAnalytics($share['site'], $share['plan'], $range, $from, $to);
        $watermark = !empty($share['plan']['share_watermark']) || !empty($share['share']['watermark_enabled']);
        Response::json([
            'auth_mode' => 'share_link',
            'watermark' => $watermark,
            'analytics' => $analytics,
        ]);
    }

    // Mode 2: Bearer Read-Only API Key (Premium) or Session login
    $authMode = 'session';
    $user = null;
    $apiAuth = AuthService::authenticateReadOnlyApiKey();
    if ($apiAuth !== null) {
        $user = $apiAuth['user'];
        $authMode = 'api_key';
    } else {
        $user = AuthService::currentUser();
    }

    if ($user === null) {
        Response::error('UNAUTHORIZED', 'Sesi login atau Bearer API Key yang valid diperlukan.', 401);
    }

    $ownerId = (int) $user['tenant_owner_id'];
    $plan = $user['billing']['plan'];
    $sites = SiteService::listSites($ownerId);

    if ($requestedSiteId > 0) {
        $site = SiteService::getOwnedSite($ownerId, $requestedSiteId);
        if ($site === null) {
            Response::error('SITE_NOT_FOUND', 'Domain tidak ditemukan pada akun Anda.', 404);
        }
    } else {
        $site = null;
        foreach ($sites as $s) {
            if (!empty($s['is_active']) && empty($s['is_locked'])) {
                $site = $s;
                break;
            }
        }
        if ($site === null && $sites !== []) {
            $site = $sites[0];
        }
    }

    if ($site === null) {
        Response::json([
            'auth_mode' => $authMode,
            'site' => null,
            'analytics' => null,
            'plan' => $plan,
        ]);
    }

    $analytics = AnalyticsService::getSiteAnalytics($site, $plan, $range, $from, $to);

    Response::json([
        'auth_mode' => $authMode,
        'analytics' => $analytics,
        'usage' => $user['billing']['usage'],
        'subscription' => $user['billing']['subscription'],
    ]);
} catch (\InvalidArgumentException $e) {
    Response::error('VALIDATION_ERROR', $e->getMessage(), 400);
} catch (\Throwable $e) {
    \From\Core\Logger::error('stats', 'Error in /api/stats.php', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Gagal memuat statistik analitik.', 500);
}
