<?php

declare(strict_types=1);

/**
 * From — Billing, Plan Upgrade/Downgrade (Invariant #6), Grace Status & Payment Logs API
 * Endpoint: GET/POST /api/billing.php
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Config;
use From\Core\Database;
use From\Core\Response;
use From\Core\Security;
use From\Services\AuditLogger;
use From\Services\AuthService;
use From\Services\NotificationService;
use From\Services\SiteService;
use From\Services\SubscriptionService;

$user = AuthService::requireApiUser();
$ownerId = (int) $user['tenant_owner_id'];
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    if ($method === 'GET') {
        $billing = SubscriptionService::ensureUserBilling($ownerId);
        $sites = SiteService::listSites($ownerId);
        $payments = Database::fetchAll(
            'SELECT id, amount, plan_code, payment_method, reference_id, status, notes, verified_at, created_at
             FROM payment_logs WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 25',
            [$ownerId]
        );
        Response::json([
            'billing' => $billing,
            // Paket internal (superadmin `unlimited`) tidak pernah ditawarkan ke tenant.
            'plans' => SubscriptionService::publicPlans(),
            'sites' => $sites,
            'payments' => $payments,
        ]);
    }

    if ($method !== 'POST') {
        Response::error('METHOD_NOT_ALLOWED', 'Metode HTTP tidak didukung.', 405);
    }

    $body = Response::requestBody();
    Security::requireCsrf(isset($body['_csrf']) ? (string) $body['_csrf'] : null);
    $action = (string) ($body['action'] ?? '');

    // Akun superadmin selalu memakai paket internal unlimited: tanpa tagihan bulanan,
    // tanpa invoice, tanpa pembayaran, tanpa uji coba.
    if (SubscriptionService::isAdminUser($ownerId)) {
        Response::error(
            'FORBIDDEN',
            \From\Core\I18n::t('Superadmin accounts always use the unlimited plan and are never billed.'),
            403
        );
    }

    switch ($action) {
        case 'change_plan':
            // Perubahan paket dari tenant WAJIB melewati SubscriptionService::requestPlanChange():
            // turun paket langsung berlaku, naik paket hanya lewat payment_logs/webhook
            // (atau setting billing.self_service_upgrade), dan uji coba sekali per akun.
            // Status langganan tidak pernah diambil dari klien.
            if ($user['team_role'] === 'viewer') {
                Response::error('FORBIDDEN', \From\Core\I18n::t('The viewer role cannot change the subscription plan.'), 403);
            }
            $newPlan = strtolower(trim((string) ($body['plan_code'] ?? '')));
            if ($newPlan === '') {
                Response::error('VALIDATION_ERROR', \From\Core\I18n::t('Choose a plan first.'), 400);
            }
            $useTrial = filter_var($body['use_trial'] ?? false, FILTER_VALIDATE_BOOL);
            try {
                $res = SubscriptionService::requestPlanChange($ownerId, $newPlan, $useTrial);
            } catch (\DomainException $e) {
                Response::error('TRIAL_ALREADY_USED', $e->getMessage(), 403);
            }
            if (($res['mode'] ?? '') === 'payment_required') {
                Response::error('PAYMENT_REQUIRED', (string) $res['message'], 402, [
                    'plan_code' => (string) $res['plan_code'],
                    'plan_name' => (string) $res['plan_name'],
                    'amount_idr' => (int) $res['amount_idr'],
                    'trial_available' => (bool) $res['trial_available'],
                    'trial_days' => (int) $res['trial_days'],
                    'pending_payment' => $res['pending_payment'],
                    'payment_enabled' => \From\Services\SettingsService::paymentEnabled(),
                ]);
            }
            Response::json([
                'result' => $res,
                'billing' => SubscriptionService::ensureUserBilling($ownerId),
                'sites' => SiteService::listSites($ownerId),
            ]);
            break;

        case 'downgrade_select':
            if ($user['team_role'] === 'viewer') {
                Response::error('FORBIDDEN', 'Role Viewer tidak dapat memilih domain aktif.', 403);
            }
            $keepIds = is_array($body['keep_site_ids'] ?? null) ? array_map('intval', $body['keep_site_ids']) : [];
            $res = SubscriptionService::resolveDowngradeDomainSelection($ownerId, $keepIds);
            $sites = SiteService::listSites($ownerId);
            $billing = SubscriptionService::ensureUserBilling($ownerId);
            Response::json([
                'selection' => $res,
                'sites' => $sites,
                'billing' => $billing,
            ]);
            break;

        case 'submit_manual_payment':
            if (!\From\Services\SettingsService::paymentEnabled()) {
                Response::error('PAYMENT_DISABLED', 'Pembayaran manual sedang dinonaktifkan oleh operator.', 403);
            }
            $planCode = strtolower(trim((string) ($body['plan_code'] ?? 'starter')));
            $plans = Config::plans();
            if (!isset($plans[$planCode]) || $planCode === 'free') {
                Response::error('VALIDATION_ERROR', 'Pilih paket berbayar yang valid (starter atau premium).', 400);
            }
            $payMethod = mb_substr(trim((string) ($body['payment_method'] ?? 'manual_transfer')), 0, 64);
            $notes = mb_substr(trim((string) ($body['notes'] ?? '')), 0, 250);
            $refId = 'MAN-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $amount = (int) ($plans[$planCode]['price_idr'] ?? 0);
            $now = Database::nowUtc();

            Database::execute(
                'INSERT INTO payment_logs (user_id, amount, plan_code, payment_method, reference_id, status, notes, created_at)
                 VALUES (?, ?, ?, ?, ?, \'pending\', ?, ?)',
                [$ownerId, $amount, $planCode, $payMethod, $refId, $notes !== '' ? $notes : 'Menunggu verifikasi pembayaran manual', $now]
            );
            AuditLogger::log($ownerId, 'billing.manual_payment_submitted', [
                'reference_id' => $refId,
                'plan_code' => $planCode,
                'amount' => $amount,
            ]);
            NotificationService::push(
                $ownerId,
                null,
                'payment_submitted',
                'info',
                'Konfirmasi Pembayaran Diterima (' . $refId . ')',
                "Permintaan upgrade ke paket {$plans[$planCode]['name']} sebesar Rp " . number_format($amount, 0, ',', '.') . " sedang diverifikasi."
            );
            Response::json([
                'payment' => Database::fetchOne('SELECT * FROM payment_logs WHERE reference_id = ?', [$refId]),
            ], 201);
            break;

        case 'verify_payment':
            // Verifikasi pembayaran adalah wewenang admin (/admin/payments) atau webhook
            // gateway. Tenant tidak boleh mengaktifkan paketnya sendiri.
            Response::error(
                'FORBIDDEN',
                \From\Core\I18n::t('Payments are verified by an admin or the gateway webhook.'),
                403
            );
            break;

        default:
            Response::error('INVALID_ACTION', 'Aksi billing tidak dikenali.', 400);
    }
} catch (\InvalidArgumentException $e) {
    Response::error('VALIDATION_ERROR', $e->getMessage(), 400);
} catch (\Throwable $e) {
    \From\Core\Logger::error('billing', 'Error in /api/billing.php', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Terjadi kesalahan pada layanan billing.', 500);
}
