<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\I18n;
use From\Core\Crypto;
use From\Core\Database;
use From\Core\Security;
use From\Core\SsrfGuard;

/**
 * SaaS Billing, Encrypted Secrets (AES-256-GCM), Read-Only API Keys, Team Members,
 * Audit Logs, and Idempotent Billing Webhook Handler (POST /api/billing-webhook.php).
 */
final class BillingService
{
    /**
     * Save encrypted webhook URL & secret (AES-256-GCM) for alert delivery (Premium feature).
     * Validates webhook URL against SSRF guard (Invariant #3) before saving.
     */
    public static function updateWebhookConfig(int $userId, string $planCode, ?string $webhookUrl, ?string $webhookSecret): array
    {
        $plan = Config::plan($planCode);
        if (empty($plan['webhook_alerts'])) {
            throw new \DomainException(I18n::t('Alert webhook integration is available on the Premium plan only.'));
        }

        $urlClean = trim((string) $webhookUrl);
        $secretClean = trim((string) $webhookSecret);
        $now = Database::nowUtc();

        if ($urlClean === '') {
            Database::execute(
                'UPDATE users SET webhook_url_enc = NULL, webhook_secret_enc = NULL, updated_at = ? WHERE id = ?',
                [$now, $userId]
            );
            AuditLogger::log($userId, 'settings.webhook_cleared');
            return ['configured' => false, 'masked_url' => ''];
        }

        // Validate URL via SsrfGuard to block SSRF targets (localhost, private IPs, metadata endpoints)
        $check = SsrfGuard::validateUrl($urlClean, false);
        if (!$check['valid']) {
            throw new \InvalidArgumentException(I18n::t('Unsafe webhook URL: ') . (string) $check['error']);
        }

        $urlEnc = Crypto::encrypt($urlClean);
        $secretEnc = $secretClean !== '' ? Crypto::encrypt($secretClean) : null;

        if ($secretEnc !== null) {
            Database::execute(
                'UPDATE users SET webhook_url_enc = ?, webhook_secret_enc = ?, updated_at = ? WHERE id = ?',
                [$urlEnc, $secretEnc, $now, $userId]
            );
        } else {
            Database::execute(
                'UPDATE users SET webhook_url_enc = ?, updated_at = ? WHERE id = ?',
                [$urlEnc, $now, $userId]
            );
        }

        AuditLogger::log($userId, 'settings.webhook_updated', ['host' => $check['host']]);
        return [
            'configured' => true,
            'masked_url' => Crypto::maskSecret($urlClean),
            'host' => $check['host'],
        ];
    }

    /**
     * Create a new Read-Only API Key (Premium feature). Plaintext key is returned ONLY ONCE.
     * @return array<string, mixed>
     */
    public static function createApiKey(int $userId, string $planCode, string $name = 'Read-Only API Key'): array
    {
        $plan = Config::plan($planCode);
        if (empty($plan['api_key'])) {
            throw new \DomainException(I18n::t('Read-only API keys are available on the Premium plan only.'));
        }

        $cleanName = mb_substr(trim($name) !== '' ? trim($name) : 'Read-Only API Key', 0, 80);
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $rand = '';
        for ($i = 0; $i < 36; $i++) {
            $rand .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $rawKey = 'from_ro_' . $rand;
        $prefix = substr($rawKey, 0, 14);
        $hash = hash('sha256', $rawKey);
        $now = Database::nowUtc();

        Database::execute(
            'INSERT INTO api_keys (user_id, name, key_prefix, key_hash, created_at) VALUES (?, ?, ?, ?, ?)',
            [$userId, $cleanName, $prefix, $hash, $now]
        );
        $id = Database::lastInsertId();
        AuditLogger::log($userId, 'api_key.created', ['key_id' => $id, 'name' => $cleanName, 'prefix' => $prefix]);

        return [
            'id' => $id,
            'name' => $cleanName,
            'key_prefix' => $prefix,
            'raw_key' => $rawKey,
            'created_at' => $now,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listApiKeys(int $userId): array
    {
        return Database::fetchAll(
            'SELECT id, name, key_prefix, last_used_at, revoked_at, created_at
             FROM api_keys WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 20',
            [$userId]
        );
    }

    public static function revokeApiKey(int $userId, int $keyId): void
    {
        $now = Database::nowUtc();
        $affected = Database::execute(
            'UPDATE api_keys SET revoked_at = ? WHERE id = ? AND user_id = ? AND revoked_at IS NULL',
            [$now, $keyId, $userId]
        );
        if ($affected === 0) {
            throw new \InvalidArgumentException(I18n::t('API key not found or already revoked.'));
        }
        AuditLogger::log($userId, 'api_key.revoked', ['key_id' => $keyId]);
    }

    /**
     * Invite a team member (Premium feature).
     * @return array<string, mixed>
     */
    public static function inviteTeamMember(int $ownerId, string $planCode, string $email, string $role = 'viewer'): array
    {
        $plan = Config::plan($planCode);
        if (empty($plan['team_members'])) {
            throw new \DomainException(I18n::t('Team members are available on the Premium plan only.'));
        }
        $emailClean = strtolower(trim($email));
        if (!filter_var($emailClean, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException(I18n::t('Invalid team member email address.'));
        }
        $cleanRole = strtolower(trim($role));
        if (!in_array($cleanRole, ['admin', 'viewer'], true)) {
            throw new \InvalidArgumentException(I18n::t('The team member role must be admin or viewer.'));
        }
        $seatCap = (int) ($plan['max_team_members'] ?? 0);
        $seatsUsed = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM team_members WHERE owner_user_id = ? AND status != 'revoked'",
            [$ownerId]
        );
        if ($seatCap > 0 && $seatsUsed >= $seatCap) {
            throw new \DomainException("Batas anggota tim paket {$plan['name']} ({$seatCap} seat) tercapai. Cabut anggota lain atau upgrade paket.");
        }
        $now = Database::nowUtc();
        $token = bin2hex(random_bytes(20));
        $tokenHash = hash('sha256', $token);

        $existingUser = Database::fetchOne('SELECT id FROM users WHERE email = ?', [$emailClean]);
        $owner = Database::fetchOne('SELECT email FROM users WHERE id = ?', [$ownerId]);
        if ($owner !== null && strtolower((string) $owner['email']) === $emailClean) {
            throw new \InvalidArgumentException(I18n::t('The account owner is already the main admin.'));
        }

        $existing = Database::fetchOne(
            'SELECT id FROM team_members WHERE owner_user_id = ? AND invited_email = ?',
            [$ownerId, $emailClean]
        );
        if ($existing !== null) {
            throw new \InvalidArgumentException(I18n::t('That email has already been invited to your team.'));
        }

        $status = $existingUser !== null ? 'active' : 'pending';
        $memberUserId = $existingUser !== null ? (int) $existingUser['id'] : null;

        Database::execute(
            'INSERT INTO team_members (owner_user_id, member_user_id, invited_email, role, status, invite_token_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$ownerId, $memberUserId, $emailClean, $cleanRole, $status, $tokenHash, $now]
        );
        $id = Database::lastInsertId();
        AuditLogger::log($ownerId, 'team.member_invited', ['email' => $emailClean, 'role' => $cleanRole]);
        NotificationService::push(
            $ownerId,
            null,
            'team_invite',
            'info',
            'Anggota Tim Ditambahkan (' . $cleanRole . ')',
            "{$emailClean} ditambahkan sebagai anggota tim ({$cleanRole}, status: {$status})."
        );

        return [
            'id' => $id,
            'invited_email' => $emailClean,
            'role' => $cleanRole,
            'status' => $status,
            'created_at' => $now,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listTeamMembers(int $ownerId): array
    {
        return Database::fetchAll(
            'SELECT id, member_user_id, invited_email, role, status, created_at
             FROM team_members WHERE owner_user_id = ? AND status != \'revoked\' ORDER BY created_at ASC, id ASC',
            [$ownerId]
        );
    }

    public static function revokeTeamMember(int $ownerId, int $memberId): void
    {
        $affected = Database::execute(
            'UPDATE team_members SET status = \'revoked\' WHERE id = ? AND owner_user_id = ?',
            [$memberId, $ownerId]
        );
        if ($affected === 0) {
            throw new \InvalidArgumentException(I18n::t('Team member not found.'));
        }
        AuditLogger::log($ownerId, 'team.member_revoked', ['member_id' => $memberId]);
    }

    /**
     * Verify & process idempotent billing webhook (POST /api/billing-webhook.php).
     * Supports signature verification (HMAC-SHA256) or shared secret header, and strict idempotency on reference_id.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function processBillingWebhook(
        array $body,
        string $rawBody,
        string $signatureHeader,
        string $secretHeader
    ): array {
        $configuredSecret = (string) SettingsService::get('payment.webhook_secret', (string) Config::get('app.billing_webhook_secret', ''));
        if (!self::verifyWebhookAuth($rawBody, $signatureHeader, $secretHeader, $configuredSecret)) {
            throw new \RuntimeException('UNAUTHORIZED_WEBHOOK');
        }

        $event = strtolower(trim((string) ($body['event'] ?? 'payment.paid')));
        $referenceId = trim((string) ($body['reference_id'] ?? $body['invoice_id'] ?? ''));
        if ($referenceId === '' || strlen($referenceId) > 100) {
            throw new \InvalidArgumentException(I18n::t('The reference_id field is required (max 100 characters).'));
        }

        $userId = (int) ($body['user_id'] ?? 0);
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $user = null;
        if ($userId > 0) {
            $user = Database::fetchOne('SELECT * FROM users WHERE id = ?', [$userId]);
        } elseif ($email !== '') {
            $user = Database::fetchOne('SELECT * FROM users WHERE email = ?', [$email]);
        }
        if ($user === null) {
            throw new \InvalidArgumentException(I18n::t('Customer (user_id or email) not found.'));
        }
        $targetUserId = (int) $user['id'];

        // Superadmin tidak pernah ditagih: webhook tidak boleh membuat invoice/paket
        // berbayar untuk akun internal (paket efektifnya selalu unlimited).
        if ((int) ($user['is_admin'] ?? 0) === 1 || SubscriptionService::isAdminUser($targetUserId)) {
            throw new \InvalidArgumentException(I18n::t('Superadmin accounts always use the unlimited plan and are never billed.'));
        }

        $planCode = strtolower(trim((string) ($body['plan_code'] ?? $body['plan'] ?? $user['plan_code'])));
        if (!isset(Config::plans()[$planCode])) {
            throw new \InvalidArgumentException(I18n::t('Invalid plan code: ') . $planCode);
        }

        $amount = isset($body['amount']) ? max(0, (int) $body['amount']) : (int) Config::plan($planCode)['price_idr'];
        $paymentMethod = mb_substr(trim((string) ($body['payment_method'] ?? 'payment_gateway')), 0, 64);
        $now = Database::nowUtc();

        // Idempotency check on payment_logs.reference_id
        $existingPay = Database::fetchOne('SELECT * FROM payment_logs WHERE reference_id = ?', [$referenceId]);
        if ($existingPay !== null) {
            return [
                'idempotent_replay' => true,
                'reference_id' => $referenceId,
                'payment_status' => $existingPay['status'],
                'event' => $event,
            ];
        }

        if (in_array($event, ['payment.paid', 'subscription.renewed'], true)) {
            Database::execute(
                'INSERT INTO payment_logs (user_id, amount, plan_code, payment_method, reference_id, status, notes, payload_json, verified_at, created_at)
                 VALUES (?, ?, ?, ?, ?, \'paid\', ?, ?, ?, ?)',
                [
                    $targetUserId,
                    $amount,
                    $planCode,
                    $paymentMethod,
                    $referenceId,
                    'Webhook otomatis: ' . $event,
                    json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $now,
                    $now,
                ]
            );

            $changeRes = SubscriptionService::changePlan($targetUserId, $planCode, 'active');
            NotificationService::push(
                $targetUserId,
                null,
                'billing_webhook_paid',
                'info',
                I18n::t('Payment successful (') . $referenceId . ')',
                "Paket " . Config::plan($planCode)['name'] . " telah aktif melalui konfirmasi payment gateway."
            );
            AuditLogger::log($targetUserId, 'billing.webhook_paid', [
                'reference_id' => $referenceId,
                'plan_code' => $planCode,
                'amount' => $amount,
            ]);

            return [
                'idempotent_replay' => false,
                'event' => $event,
                'reference_id' => $referenceId,
                'user_id' => $targetUserId,
                'plan_code' => $planCode,
                'subscription_result' => $changeRes,
            ];
        }

        if ($event === 'payment.failed' || $event === 'subscription.past_due') {
            $graceDays = max(2, (int) ($body['grace_days'] ?? 3));
            $graceUntil = Database::dateAddUtc($now, "+{$graceDays} days");
            Database::execute(
                'INSERT INTO payment_logs (user_id, amount, plan_code, payment_method, reference_id, status, notes, payload_json, created_at)
                 VALUES (?, ?, ?, ?, ?, \'failed\', ?, ?, ?)',
                [
                    $targetUserId,
                    $amount,
                    $planCode,
                    $paymentMethod,
                    $referenceId,
                    'Webhook: ' . $event,
                    json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $now,
                ]
            );
            Database::execute(
                'UPDATE subscriptions SET status = \'past_due\', grace_until = ?, updated_at = ? WHERE user_id = ?',
                [$graceUntil, $now, $targetUserId]
            );
            NotificationService::push(
                $targetUserId,
                null,
                'billing_past_due',
                'warning',
                I18n::t('Payment failed — grace period active'),
                "Pembayaran {$referenceId} gagal. Akun berstatus past_due hingga {$graceUntil} UTC."
            );
            AuditLogger::log($targetUserId, 'billing.webhook_past_due', ['reference_id' => $referenceId, 'grace_until' => $graceUntil]);

            return [
                'idempotent_replay' => false,
                'event' => $event,
                'reference_id' => $referenceId,
                'status' => 'past_due',
                'grace_until' => $graceUntil,
            ];
        }

        if ($event === 'subscription.expired') {
            Database::execute(
                'INSERT INTO payment_logs (user_id, amount, plan_code, payment_method, reference_id, status, notes, payload_json, created_at)
                 VALUES (?, ?, ?, ?, ?, \'expired\', ?, ?, ?)',
                [
                    $targetUserId,
                    $amount,
                    $planCode,
                    $paymentMethod,
                    $referenceId,
                    'Webhook: subscription.expired',
                    json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $now,
                ]
            );
            SubscriptionService::handleSubscriptionExpired($targetUserId);
            AuditLogger::log($targetUserId, 'billing.webhook_expired', ['reference_id' => $referenceId]);

            return [
                'idempotent_replay' => false,
                'event' => $event,
                'reference_id' => $referenceId,
                'status' => 'expired_downgraded',
            ];
        }

        throw new \InvalidArgumentException(I18n::t('Unsupported webhook event: ') . $event);
    }

    /**
     * Fetch recent audit logs for the authenticated user's tenant.
     * @return list<array<string, mixed>>
     */
    public static function getAuditLogs(int $userId, int $limit = 30): array
    {
        return Database::fetchAll(
            'SELECT id, action, ip_address, meta_json, created_at
             FROM audit_logs WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ?',
            [$userId, max(1, min(100, $limit))]
        );
    }

    private static function verifyWebhookAuth(string $rawBody, string $signatureHeader, string $secretHeader, string $configuredSecret): bool
    {
        if ($configuredSecret === '') {
            return false;
        }
        if ($signatureHeader !== '') {
            $provided = trim($signatureHeader);
            if (str_starts_with(strtolower($provided), 'sha256=')) {
                $provided = substr($provided, 7);
            }
            $expected = hash_hmac('sha256', $rawBody, $configuredSecret);
            if (hash_equals($expected, $provided)) {
                return true;
            }
        }
        if ($secretHeader !== '' && hash_equals($configuredSecret, trim($secretHeader))) {
            return true;
        }
        return false;
    }
}
