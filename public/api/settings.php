<?php

declare(strict_types=1);

/**
 * From — Account, Security, Encrypted Webhook, API Key, Team & Custom CNAME Settings API
 * Endpoint: GET/POST /api/settings.php
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Crypto;
use From\Core\Database;
use From\Core\Response;
use From\Core\Security;
use From\Services\AuditLogger;
use From\Services\AuthService;
use From\Services\BillingService;
use From\Services\SiteService;

$user = AuthService::requireApiUser();
$ownerId = (int) $user['tenant_owner_id'];
$plan = $user['billing']['plan'];
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    if ($method === 'GET') {
        $ownerRow = Database::fetchOne(
            'SELECT id, name, email, plan_code, digest_frequency, self_excluded, webhook_url_enc, webhook_secret_enc FROM users WHERE id = ?',
            [$ownerId]
        );
        $maskedWebhook = null;
        $hasWebhookSecret = false;
        if ($ownerRow !== null) {
            $decUrl = Crypto::decrypt($ownerRow['webhook_url_enc'] ?? null);
            $maskedWebhook = $decUrl !== null ? Crypto::maskSecret($decUrl) : null;
            $hasWebhookSecret = !empty($ownerRow['webhook_secret_enc']);
        }
        Response::json([
            'profile' => [
                'name' => $ownerRow['name'] ?? $user['name'],
                'email' => $ownerRow['email'] ?? $user['email'],
                'digest_frequency' => $ownerRow['digest_frequency'] ?? 'none',
                'self_excluded' => (int) ($ownerRow['self_excluded'] ?? 0) === 1,
                'webhook_masked_url' => $maskedWebhook,
                'has_webhook_secret' => $hasWebhookSecret,
            ],
            'plan' => $plan,
            'api_keys' => BillingService::listApiKeys($ownerId),
            'team_members' => BillingService::listTeamMembers($ownerId),
            'sites' => SiteService::listSites($ownerId),
            'audit_logs' => BillingService::getAuditLogs($ownerId, 30),
        ]);
    }

    if ($method !== 'POST') {
        Response::error('METHOD_NOT_ALLOWED', 'Metode HTTP tidak didukung.', 405);
    }

    $body = Response::requestBody();
    Security::requireCsrf(isset($body['_csrf']) ? (string) $body['_csrf'] : null);
    $action = (string) ($body['action'] ?? '');

    switch ($action) {
        case 'update_profile':
            $name = trim((string) ($body['name'] ?? $user['name']));
            if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
                Response::error('VALIDATION_ERROR', 'Nama harus 2–120 karakter.', 400);
            }
            $selfExcluded = !empty($body['self_excluded']) ? 1 : 0;
            $digest = (string) ($body['digest_frequency'] ?? $user['digest_frequency'] ?? 'none');
            $allowedDigests = is_array($plan['digest_options'] ?? null) ? $plan['digest_options'] : ['none'];
            if (!in_array($digest, $allowedDigests, true)) {
                $digest = 'none';
            }
            $now = Database::nowUtc();
            Database::execute(
                'UPDATE users SET name = ?, self_excluded = ?, digest_frequency = ?, updated_at = ? WHERE id = ?',
                [$name, $selfExcluded, $digest, $now, $ownerId]
            );
            AuditLogger::log($ownerId, 'settings.profile_updated', ['digest' => $digest, 'self_excluded' => $selfExcluded]);
            Response::json(['updated' => true, 'name' => $name, 'digest_frequency' => $digest, 'self_excluded' => $selfExcluded === 1]);
            break;

        case 'change_password':
            $cur = (string) ($body['current_password'] ?? '');
            $nw = (string) ($body['new_password'] ?? '');
            $res = AuthService::changePassword((int) $user['id'], $cur, $nw);
            if (!$res['ok']) {
                Response::error('PASSWORD_CHANGE_FAILED', (string) ($res['error'] ?? 'Gagal mengubah password.'), 400);
            }
            Response::json(['changed' => true]);
            break;

        case 'update_webhook':
            if ($user['team_role'] === 'viewer') {
                Response::error('FORBIDDEN', 'Role Viewer tidak dapat mengubah webhook.', 403);
            }
            $res = BillingService::updateWebhookConfig(
                $ownerId,
                (string) $plan['code'],
                isset($body['webhook_url']) ? (string) $body['webhook_url'] : null,
                isset($body['webhook_secret']) ? (string) $body['webhook_secret'] : null
            );
            Response::json(['webhook' => $res]);
            break;

        case 'create_api_key':
            if ($user['team_role'] === 'viewer') {
                Response::error('FORBIDDEN', 'Role Viewer tidak dapat membuat API key.', 403);
            }
            $created = BillingService::createApiKey($ownerId, (string) $plan['code'], (string) ($body['name'] ?? 'Read-Only API Key'));
            Response::json(['api_key' => $created], 201);
            break;

        case 'revoke_api_key':
            if ($user['team_role'] === 'viewer') {
                Response::error('FORBIDDEN', 'Role Viewer tidak dapat mencabut API key.', 403);
            }
            BillingService::revokeApiKey($ownerId, (int) ($body['key_id'] ?? 0));
            Response::json(['revoked' => true]);
            break;

        case 'invite_team_member':
            if ($user['team_role'] === 'viewer') {
                Response::error('FORBIDDEN', 'Role Viewer tidak dapat mengundang anggota tim.', 403);
            }
            $member = BillingService::inviteTeamMember(
                $ownerId,
                (string) $plan['code'],
                (string) ($body['email'] ?? ''),
                (string) ($body['role'] ?? 'viewer')
            );
            Response::json(['member' => $member], 201);
            break;

        case 'revoke_team_member':
            if ($user['team_role'] === 'viewer') {
                Response::error('FORBIDDEN', 'Role Viewer tidak dapat mencabut anggota tim.', 403);
            }
            BillingService::revokeTeamMember($ownerId, (int) ($body['member_id'] ?? 0));
            Response::json(['revoked' => true]);
            break;

        case 'set_custom_cname':
            if ($user['team_role'] === 'viewer') {
                Response::error('FORBIDDEN', 'Role Viewer tidak dapat mengubah CNAME.', 403);
            }
            if (empty($plan['custom_cname'])) {
                Response::error('FEATURE_NOT_AVAILABLE', 'Custom Collector CNAME / Proxy hanya tersedia pada paket Premium.', 403);
            }
            $siteId = (int) ($body['site_id'] ?? 0);
            $cname = Security::normalizeDomain((string) ($body['custom_collector_domain'] ?? ''));
            if ($cname !== '' && !Security::isValidDomain($cname)) {
                Response::error('VALIDATION_ERROR', 'Domain Custom CNAME tidak valid.', 400);
            }
            $site = SiteService::getOwnedSite($ownerId, $siteId);
            if ($site === null) {
                Response::error('SITE_NOT_FOUND', 'Domain tidak ditemukan.', 404);
            }
            Database::execute(
                'UPDATE sites SET custom_collector_domain = ?, updated_at = ? WHERE id = ? AND user_id = ?',
                [$cname !== '' ? $cname : null, Database::nowUtc(), $siteId, $ownerId]
            );
            AuditLogger::log($ownerId, 'site.custom_cname_updated', ['site_id' => $siteId, 'cname' => $cname]);
            Response::json(['updated' => true, 'custom_collector_domain' => $cname]);
            break;

        default:
            Response::error('INVALID_ACTION', 'Aksi pengaturan tidak dikenali.', 400);
    }
} catch (\InvalidArgumentException $e) {
    Response::error('VALIDATION_ERROR', $e->getMessage(), 400);
} catch (\DomainException $e) {
    Response::error('PLAN_FEATURE_LOCKED', $e->getMessage(), 403);
} catch (\Throwable $e) {
    \From\Core\Logger::error('settings', 'Error in /api/settings.php', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Gagal menyimpan pengaturan.', 500);
}
