<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Response;
use From\Core\Security;
use From\Services\AuthService;
use From\Services\SiteService;
use From\Services\SubscriptionService;

$user = AuthService::requireApiUser();
$ownerId = (int) $user['tenant_owner_id'];
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    if ($method === 'GET') {
        $sites = SiteService::listSites($ownerId);
        $plan = $user['billing']['plan'];
        $appUrl = (string) \From\Core\Config::get('app.url', '');
        foreach ($sites as &$s) {
            $s['embed'] = SiteService::buildEmbedSnippet($s, $appUrl, !empty($plan['custom_cname']));
        }
        unset($s);
        Response::json(['sites' => $sites, 'plan' => $plan]);
    }

    if ($method === 'POST' || $method === 'DELETE') {
        $body = Response::requestBody();
        Security::requireCsrf(isset($body['_csrf']) ? (string) $body['_csrf'] : null);

        $action = $method === 'DELETE' ? 'delete' : (string) ($body['action'] ?? '');
        $siteId = (int) ($body['site_id'] ?? $_GET['site_id'] ?? 0);

        switch ($action) {
            case 'create':
                if ($user['team_role'] === 'viewer') {
                    Response::error('FORBIDDEN', 'Role Viewer tidak diizinkan menambah domain.', 403);
                }
                $site = SiteService::createSite($ownerId, $body, (int) $user['id']);
                $embed = SiteService::buildEmbedSnippet($site, (string) \From\Core\Config::get('app.url', ''), !empty($user['billing']['plan']['custom_cname']));
                Response::json(['site' => $site, 'embed' => $embed], 201);
                break;

            case 'update':
                if ($user['team_role'] === 'viewer') {
                    Response::error('FORBIDDEN', 'Role Viewer tidak diizinkan mengubah domain.', 403);
                }
                $site = SiteService::updateSite($ownerId, $siteId, $body);
                Response::json(['site' => $site]);
                break;

            case 'regenerate_key':
                if ($user['team_role'] === 'viewer') {
                    Response::error('FORBIDDEN', 'Role Viewer tidak diizinkan merotasi site key.', 403);
                }
                $site = SiteService::regenerateSiteKey($ownerId, $siteId);
                Response::json(['site' => $site]);
                break;

            case 'delete':
                if ($user['team_role'] === 'viewer') {
                    Response::error('FORBIDDEN', 'Role Viewer tidak diizinkan menghapus domain.', 403);
                }
                SiteService::deleteSite($ownerId, $siteId);
                Response::json(['deleted' => true, 'site_id' => $siteId]);
                break;

            case 'share_create':
                $link = SiteService::createOrGetShareLink($ownerId, $siteId);
                Response::json(['share_link' => $link], 201);
                break;

            case 'share_revoke':
                SiteService::revokeShareLink($ownerId, $siteId);
                Response::json(['revoked' => true]);
                break;

            case 'self_exclusion':
                $exclude = !empty($body['exclude']);
                SiteService::setSelfExclusion((int) $user['id'], $exclude);
                Response::json(['self_excluded' => $exclude]);
                break;

            case 'downgrade_select':
                if ($user['team_role'] === 'viewer') {
                    Response::error('FORBIDDEN', 'Role Viewer tidak diizinkan mengubah konfigurasi domain.', 403);
                }
                $keepIds = is_array($body['keep_site_ids'] ?? null) ? $body['keep_site_ids'] : [];
                $res = SubscriptionService::resolveDowngradeDomainSelection($ownerId, array_map('intval', $keepIds));
                Response::json(['selection' => $res]);
                break;

            default:
                Response::error('INVALID_ACTION', 'Aksi tidak dikenali.', 400);
        }
    }

    Response::error('METHOD_NOT_ALLOWED', 'Metode HTTP tidak didukung.', 405);
} catch (\InvalidArgumentException $e) {
    Response::error('VALIDATION_ERROR', $e->getMessage(), 400);
} catch (\DomainException $e) {
    Response::error('PLAN_LIMIT_REACHED', $e->getMessage(), 403);
} catch (\Throwable $e) {
    \From\Core\Logger::error('sites', 'Unhandled error in /api/sites.php', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Terjadi kesalahan internal pada layanan domain.', 500);
}
