<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\I18n;
use From\Core\Database;
use From\Core\Logger;

/**
 * Manages subscription plans (Free, Starter, Premium), monthly pageview quotas,
 * 80% warning + 100% 2-3 day Grace Period (Invariant #5), and deterministic +
 * interactive Downgrade Rule (Invariant #6).
 */
final class SubscriptionService
{
    public static function currentPeriodYm(): string
    {
        return gmdate('Y-m');
    }

    /** Kode paket internal superadmin (tanpa tagihan, tanpa batas resource). */
    public const UNLIMITED_CODE = 'unlimited';

    /** True bila paket adalah paket internal "unlimited" (superadmin). */
    public static function isUnlimitedPlan(array $plan): bool
    {
        return !empty($plan['unlimited']) || (string) ($plan['code'] ?? '') === self::UNLIMITED_CODE;
    }

    /**
     * Superadmin selalu memakai paket unlimited, apa pun plan_code yang tersimpan.
     * Paket berbayar milik tenant tidak diubah sehingga pencabutan hak admin
     * mengembalikan akun ke paket aslinya.
     */
    public static function planForUserRow(?array $user): array
    {
        $isAdmin = (int) ($user['is_admin'] ?? 0) === 1;
        $code = $isAdmin ? self::UNLIMITED_CODE : (string) ($user['plan_code'] ?? 'free');
        return Config::plan($code);
    }

    public static function planForUserId(int $userId): array
    {
        $row = Database::fetchOne('SELECT plan_code, is_admin FROM users WHERE id = ?', [$userId]);
        return self::planForUserRow($row ?? []);
    }

    public static function isAdminUser(int $userId): bool
    {
        return (int) Database::fetchValue('SELECT is_admin FROM users WHERE id = ?', [$userId]) === 1;
    }

    /** Paket yang boleh dijual/ditampilkan di halaman billing (tanpa paket internal). */
    public static function publicPlans(): array
    {
        $plans = [];
        foreach (Config::plans() as $code => $plan) {
            if (self::isUnlimitedPlan($plan) || !empty($plan['internal'])) {
                continue;
            }
            $plans[$code] = $plan;
        }
        return $plans;
    }

    /**
     * Ensure subscription and current-month usage_monthly rows exist for user.
     * @return array{subscription: array<string, mixed>, usage: array<string, mixed>, plan: array<string, mixed>}
     */
    public static function ensureUserBilling(int $userId): array
    {
        $user = Database::fetchOne('SELECT id, plan_code, status, created_at, is_admin FROM users WHERE id = ?', [$userId]);
        if ($user === null) {
            throw new \RuntimeException(I18n::t('User not found.'));
        }

        // Superadmin tidak pernah ditagih dan tidak dibatasi resource: paket efektifnya
        // selalu "unlimited" (lebih tinggi dari Premium), berapa pun plan_code tersimpan.
        $isUnlimitedAccount = (int) ($user['is_admin'] ?? 0) === 1;
        $planCode = $isUnlimitedAccount ? self::UNLIMITED_CODE : (string) ($user['plan_code'] ?? 'free');
        $plan = Config::plan($planCode);
        $sub = Database::fetchOne('SELECT * FROM subscriptions WHERE user_id = ?', [$userId]);
        $now = Database::nowUtc();

        if ($sub === null) {
            $periodEnd = $isUnlimitedAccount
                ? Database::dateAddUtc($now, '+3650 days')
                : Database::dateAddUtc($now, '+30 days');
            Database::execute(
                'INSERT INTO subscriptions
                    (user_id, plan_code, status, amount_idr, started_at, current_period_start, current_period_end, downgrade_pending_selection, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)',
                [$userId, $planCode, 'active', (int) $plan['price_idr'], $now, $now, $periodEnd, $now, $now]
            );
            $sub = Database::fetchOne('SELECT * FROM subscriptions WHERE user_id = ?', [$userId]);
        } elseif ($isUnlimitedAccount) {
            // Tampil sebagai paket unlimited tanpa menulis ulang data langganan tenant:
            // tidak pernah kedaluwarsa dan tidak pernah menghasilkan tagihan.
            $sub = array_merge($sub, [
                'plan_code' => self::UNLIMITED_CODE,
                'status' => 'active',
                'amount_idr' => 0,
                'grace_until' => null,
                'downgrade_pending_selection' => 0,
                'current_period_end' => Database::dateAddUtc($now, '+3650 days'),
                'internal' => 1,
            ]);
        } else {
            // Check if paid subscription has expired -> apply expiration & downgrade rule
            if (in_array($sub['status'], ['trial', 'active'], true) && $sub['plan_code'] !== 'free') {
                $periodEndTs = strtotime((string) $sub['current_period_end'] . ' UTC') ?: 0;
                if ($periodEndTs > 0 && $periodEndTs < time()) {
                    self::handleSubscriptionExpired($userId);
                    $user = Database::fetchOne('SELECT id, plan_code, status, created_at FROM users WHERE id = ?', [$userId]);
                    $planCode = (string) ($user['plan_code'] ?? 'free');
                    $plan = Config::plan($planCode);
                    $sub = Database::fetchOne('SELECT * FROM subscriptions WHERE user_id = ?', [$userId]);
                }
            }
        }

        $periodYm = self::currentPeriodYm();
        $usage = Database::fetchOne('SELECT * FROM usage_monthly WHERE user_id = ? AND period_ym = ?', [$userId, $periodYm]);
        $quotaLimit = (int) $plan['monthly_pageviews'];

        if ($usage === null) {
            Database::execute(
                'INSERT INTO usage_monthly
                    (user_id, site_id, period_ym, pageviews_count, events_count, quota_limit, status, notified_80, created_at, updated_at)
                 VALUES (?, NULL, ?, 0, 0, ?, \'ok\', 0, ?, ?)',
                [$userId, $periodYm, $quotaLimit, $now, $now]
            );
            $usage = Database::fetchOne('SELECT * FROM usage_monthly WHERE user_id = ? AND period_ym = ?', [$userId, $periodYm]);
        } elseif ((int) $usage['quota_limit'] !== $quotaLimit) {
            // Plan quota updated (e.g. upgrade or downgrade) -> re-evaluate status
            $newStatus = self::recomputeUsageStatus((int) $usage['pageviews_count'], $quotaLimit, $usage['grace_started_at'] ?? null, $usage['grace_ends_at'] ?? null);
            Database::execute(
                'UPDATE usage_monthly SET quota_limit = ?, status = ?, updated_at = ? WHERE id = ?',
                [$quotaLimit, $newStatus, $now, (int) $usage['id']]
            );
            $usage = Database::fetchOne('SELECT * FROM usage_monthly WHERE id = ?', [(int) $usage['id']]);
        }

        return [
            'subscription' => $sub ?? [],
            'usage' => $usage ?? [],
            'plan' => $plan,
        ];
    }

    /**
     * Check if collector is allowed to accept a new event under quota + grace period (Invariant #5).
     * @return array{allowed: bool, status: string, in_grace: bool, grace_ends_at: ?string, usage_pct: float, quota_limit: int, used: int, grace_days: int}
     */
    public static function checkCollectorQuota(int $userId): array
    {
        $billing = self::ensureUserBilling($userId);
        $usage = $billing['usage'];
        $plan = $billing['plan'];

        $used = (int) ($usage['pageviews_count'] ?? 0);
        $limit = (int) ($plan['monthly_pageviews'] ?? 10000);
        $graceDays = (int) Config::get('security.quota_grace_days', 3);

        // Paket internal (superadmin): tidak ada kuota, grace period, atau pause.
        if (self::isUnlimitedPlan($plan)) {
            return [
                'allowed' => true,
                'status' => 'ok',
                'in_grace' => false,
                'grace_ends_at' => null,
                'usage_pct' => $limit > 0 ? round(($used / $limit) * 100, 2) : 0.0,
                'quota_limit' => $limit,
                'used' => $used,
                'grace_days' => $graceDays,
            ];
        }

        $graceEndsAt = $usage['grace_ends_at'] ?? null;
        $graceStartedAt = $usage['grace_started_at'] ?? null;
        $now = Database::nowUtc();
        $pct = $limit > 0 ? round(($used / $limit) * 100, 2) : 0.0;

        if ($used < $limit) {
            return [
                'allowed' => true,
                'status' => $pct >= 80.0 ? 'warning_80' : 'ok',
                'in_grace' => false,
                'grace_ends_at' => null,
                'usage_pct' => $pct,
                'quota_limit' => $limit,
                'used' => $used,
                'grace_days' => $graceDays,
            ];
        }

        // Usage >= 100% of monthly quota -> enforce 2-3 day grace period before pausing!
        if ($graceEndsAt === null || $graceStartedAt === null) {
            $graceStartedAt = $now;
            $graceEndsAt = Database::dateAddUtc($now, "+{$graceDays} days");
            Database::execute(
                'UPDATE usage_monthly
                 SET status = \'grace\', grace_started_at = ?, grace_ends_at = ?, updated_at = ?
                 WHERE id = ?',
                [$graceStartedAt, $graceEndsAt, $now, (int) $usage['id']]
            );
            NotificationService::push(
                $userId,
                null,
                'quota_grace',
                'critical',
                'Kuota Bulanan 100% Tercapai — Grace Period Aktif',
                "Kuota pageview bulanan ({$limit}) telah mencapai 100%. Pencatatan tetap aktif selama masa tenggang (grace period) {$graceDays} hari hingga {$graceEndsAt} UTC. Segera upgrade paket agar tidak dijeda otomatis."
            );
            Logger::warning('quota', 'Tenant entered quota grace period', ['user_id' => $userId, 'limit' => $limit, 'grace_ends_at' => $graceEndsAt]);
            $status = 'grace';
        } else {
            $graceEndTs = strtotime((string) $graceEndsAt . ' UTC') ?: 0;
            if ($graceEndTs > 0 && time() > $graceEndTs) {
                $status = 'paused';
                if (($usage['status'] ?? '') !== 'paused') {
                    Database::execute(
                        'UPDATE usage_monthly SET status = \'paused\', updated_at = ? WHERE id = ?',
                        [$now, (int) $usage['id']]
                    );
                    NotificationService::push(
                        $userId,
                        null,
                        'quota_paused',
                        'critical',
                        'Pencatatan Dijeda (Kuota & Grace Period Habis)',
                        I18n::t('The grace period has ended. New pageviews are paused until the plan is upgraded or a new billing cycle starts.')
                    );
                }
            } else {
                $status = 'grace';
                if (($usage['status'] ?? '') !== 'grace') {
                    Database::execute(
                        'UPDATE usage_monthly SET status = \'grace\', updated_at = ? WHERE id = ?',
                        [$now, (int) $usage['id']]
                    );
                }
            }
        }

        $allowed = $status !== 'paused';
        return [
            'allowed' => $allowed,
            'status' => $status,
            'in_grace' => $status === 'grace',
            'grace_ends_at' => $graceEndsAt,
            'usage_pct' => $pct,
            'quota_limit' => $limit,
            'used' => $used,
            'grace_days' => $graceDays,
        ];
    }

    /**
     * Atomically increment tenant's monthly usage counters and check 80% / 100% grace transitions.
     */
    public static function recordUsage(int $userId, int $siteId, bool $isPageview): void
    {
        $billing = self::ensureUserBilling($userId);
        $usage = $billing['usage'];
        $plan = $billing['plan'];
        $limit = (int) $plan['monthly_pageviews'];
        $pvInc = $isPageview ? 1 : 0;
        $now = Database::nowUtc();

        Database::execute(
            'UPDATE usage_monthly
             SET site_id = ?, pageviews_count = pageviews_count + ?, events_count = events_count + 1, updated_at = ?
             WHERE id = ?',
            [$siteId, $pvInc, $now, (int) $usage['id']]
        );

        // Paket internal tidak pernah memicu peringatan kuota / grace period.
        if (self::isUnlimitedPlan($plan)) {
            return;
        }

        $newUsed = (int) $usage['pageviews_count'] + $pvInc;
        $pct = $limit > 0 ? ($newUsed / $limit) * 100 : 0.0;

        if ($pct >= 80.0 && $pct < 100.0 && (int) ($usage['notified_80'] ?? 0) === 0) {
            Database::execute(
                'UPDATE usage_monthly SET status = \'warning_80\', notified_80 = 1, updated_at = ? WHERE id = ?',
                [$now, (int) $usage['id']]
            );
            NotificationService::push(
                $userId,
                $siteId,
                'quota_warning_80',
                'warning',
                'Pemakaian Kuota Mencapai 80%',
                "Penggunaan pageview bulan ini sudah mencapai {$newUsed} dari {$limit} ({$pct}%). Pertimbangkan upgrade paket untuk menjaga kelancaran."
            );
        } elseif ($pct >= 100.0 && empty($usage['grace_started_at'])) {
            $graceDays = (int) Config::get('security.quota_grace_days', 3);
            $graceEnds = Database::dateAddUtc($now, "+{$graceDays} days");
            Database::execute(
                'UPDATE usage_monthly
                 SET status = \'grace\', grace_started_at = ?, grace_ends_at = ?, notified_80 = 1, updated_at = ?
                 WHERE id = ?',
                [$now, $graceEnds, $now, (int) $usage['id']]
            );
            NotificationService::push(
                $userId,
                $siteId,
                'quota_grace',
                'critical',
                'Kuota Bulanan 100% Tercapai — Grace Period Aktif',
                "Kuota pageview bulanan ({$limit}) telah mencapai 100%. Grace period {$graceDays} hari aktif hingga {$graceEnds} UTC."
            );
        }
    }

    /**
     * Change or activate user's plan and automatically apply Downgrade Rule (Invariant #6) or quota reset on upgrade.
     * @return array<string, mixed>
     */
    public static function changePlan(int $userId, string $newPlanCode, string $status = 'active', ?string $oldPlanCodeOverride = null, ?int $periodDays = null): array
    {
        $plans = Config::plans();
        if (!isset($plans[$newPlanCode]) || self::isUnlimitedPlan($plans[$newPlanCode])) {
            throw new \InvalidArgumentException(I18n::t('Unknown plan: ') . $newPlanCode);
        }

        // Akun superadmin selalu unlimited dan tidak pernah ditagih — perubahan paket
        // (termasuk aktivasi lewat pembayaran) ditolak agar tidak pernah ada invoice.
        if (self::isAdminUser($userId)) {
            throw new \DomainException(I18n::t('Superadmin accounts always use the unlimited plan and are never billed.'));
        }

        $current = self::ensureUserBilling($userId);
        $oldPlanCode = $oldPlanCodeOverride ?? (string) $current['subscription']['plan_code'];
        $oldPlan = Config::plan($oldPlanCode);
        $newPlan = Config::plan($newPlanCode);
        $now = Database::nowUtc();

        Database::execute('UPDATE users SET plan_code = ?, updated_at = ? WHERE id = ?', [$newPlanCode, $now, $userId]);

        $sub = $current['subscription'];
        $cycleDays = $periodDays !== null ? max(1, $periodDays) : 30;
        $newPeriodEnd = $newPlanCode === 'free' ? Database::dateAddUtc($now, '+365 days') : Database::dateAddUtc($now, '+' . $cycleDays . ' days');

        if ($sub === null || empty($sub['id'])) {
            Database::execute(
                'INSERT INTO subscriptions
                    (user_id, plan_code, status, amount_idr, started_at, current_period_start, current_period_end, downgrade_pending_selection, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)',
                [$userId, $newPlanCode, $status, (int) $newPlan['price_idr'], $now, $now, $newPeriodEnd, $now, $now]
            );
        } else {
            // If renewed on same plan and still active in future, extend from current_period_end; else start now
            $baseTime = $now;
            if ($oldPlanCode === $newPlanCode && in_array($sub['status'], ['active', 'trial'], true)) {
                $existingEnd = (string) ($sub['current_period_end'] ?? '');
                if ($existingEnd !== '' && strtotime($existingEnd . ' UTC') > time()) {
                    $baseTime = $existingEnd;
                }
            }
            $targetEnd = $newPlanCode === 'free' ? Database::dateAddUtc($now, '+365 days') : Database::dateAddUtc($baseTime, '+' . $cycleDays . ' days');

            Database::execute(
                'UPDATE subscriptions
                 SET plan_code = ?, status = ?, amount_idr = ?, current_period_start = ?, current_period_end = ?, grace_until = NULL, updated_at = ?
                 WHERE user_id = ?',
                [$newPlanCode, $status, (int) $newPlan['price_idr'], $now, $targetEnd, $now, $userId]
            );
        }

        // Re-evaluate monthly usage quota & clear grace/paused if new limit covers usage!
        $periodYm = self::currentPeriodYm();
        $usage = Database::fetchOne('SELECT * FROM usage_monthly WHERE user_id = ? AND period_ym = ?', [$userId, $periodYm]);
        $newLimit = (int) $newPlan['monthly_pageviews'];
        if ($usage !== null) {
            $used = (int) $usage['pageviews_count'];
            if ($used < $newLimit) {
                Database::execute(
                    'UPDATE usage_monthly
                     SET quota_limit = ?, status = ?, grace_started_at = NULL, grace_ends_at = NULL, updated_at = ?
                     WHERE id = ?',
                    [$newLimit, $used >= ($newLimit * 0.8) ? 'warning_80' : 'ok', $now, (int) $usage['id']]
                );
            } else {
                Database::execute(
                    'UPDATE usage_monthly SET quota_limit = ?, updated_at = ? WHERE id = ?',
                    [$newLimit, $now, (int) $usage['id']]
                );
            }
        }

        // Digest frequency compatibility check
        $allowedDigests = $newPlan['digest_options'] ?? ['none'];
        $userRow = Database::fetchOne('SELECT digest_frequency FROM users WHERE id = ?', [$userId]);
        if ($userRow !== null && !in_array($userRow['digest_frequency'], $allowedDigests, true)) {
            $fallbackDigest = in_array('weekly', $allowedDigests, true) ? 'weekly' : 'none';
            Database::execute('UPDATE users SET digest_frequency = ?, updated_at = ? WHERE id = ?', [$fallbackDigest, $now, $userId]);
        }

        // Enforce Downgrade Rule (Invariant #6) if downgrading OR active sites exceed newPlan.max_domains
        $lockedCount = 0;
        $isDowngrade = self::planRank($newPlanCode) < self::planRank($oldPlanCode);
        $activeSitesCount = (int) Database::fetchValue('SELECT COUNT(*) FROM sites WHERE user_id = ? AND is_active = 1 AND is_locked = 0', [$userId]);

        if ($activeSitesCount > (int) $newPlan['max_domains']) {
            $lockedCount = self::enforceDowngradeDomainLimit($userId, $newPlanCode, $isDowngrade ? $oldPlanCode : null);
        }

        // Revoke excess share links if downgraded
        $maxShares = (int) ($newPlan['max_share_links'] ?? 0);
        if ($maxShares === 0) {
            Database::execute('UPDATE share_links SET is_active = 0 WHERE user_id = ?', [$userId]);
        } else {
            $activeShares = Database::fetchAll('SELECT id FROM share_links WHERE user_id = ? AND is_active = 1 ORDER BY id ASC', [$userId]);
            if (count($activeShares) > $maxShares) {
                $excessIds = array_slice(array_column($activeShares, 'id'), $maxShares);
                foreach ($excessIds as $sid) {
                    Database::execute('UPDATE share_links SET is_active = 0 WHERE id = ?', [(int) $sid]);
                }
            }
        }

        // Revoke API keys if downgraded below Premium
        if (empty($newPlan['api_key'])) {
            Database::execute('UPDATE api_keys SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', [$now, $userId]);
        }

        // Revoke team members if downgraded below Premium
        if (empty($newPlan['team_members'])) {
            Database::execute('UPDATE team_members SET status = \'revoked\' WHERE owner_user_id = ?', [$userId]);
        }

        AuditLogger::log($userId, 'subscription.plan_changed', [
            'from_plan' => $oldPlanCode,
            'to_plan' => $newPlanCode,
            'status' => $status,
            'locked_domains' => $lockedCount,
        ]);

        return [
            'old_plan' => $oldPlanCode,
            'new_plan' => $newPlanCode,
            'locked_domains' => $lockedCount,
            'downgrade_pending_selection' => $lockedCount > 0,
        ];
    }

    // -----------------------------------------------------------------------
    // Self-service plan changes (gated)
    // -----------------------------------------------------------------------

    /** Panjang uji coba paket berbayar (hari) — satu kali per akun. */
    public static function trialDays(): int
    {
        return max(1, min(30, (int) Config::get('billing.trial_days', 14)));
    }

    /**
     * Peralihan paket mandiri hanya boleh mengaktifkan paket berbayar tanpa
     * pembayaran bila operator menyalakannya (demo / instalasi internal).
     */
    public static function selfServiceUpgradeAllowed(): bool
    {
        return (string) SettingsService::get('billing.self_service_upgrade', '0') === '1';
    }

    public static function trialUsedAt(int $userId): ?string
    {
        $row = Database::fetchOne('SELECT trial_used_at FROM users WHERE id = ?', [$userId]);
        $value = $row === null ? null : ($row['trial_used_at'] ?? null);
        return ($value === null || (string) $value === '') ? null : (string) $value;
    }

    /** Uji coba gratis tersedia sekali per akun (dan bisa dimatikan operator). */
    public static function trialAvailable(int $userId): bool
    {
        if ((string) SettingsService::get('billing.trial_enabled', '1') !== '1') {
            return false;
        }
        return self::trialUsedAt($userId) === null;
    }

    /**
     * @return array{id: int, reference_id: string, amount: int, status: string, created_at: string}|null
     */
    public static function pendingPaymentFor(int $userId, string $planCode): ?array
    {
        $row = Database::fetchOne(
            "SELECT id, reference_id, amount, status, created_at FROM payment_logs
             WHERE user_id = ? AND plan_code = ? AND status = 'pending'
             ORDER BY id DESC LIMIT 1",
            [$userId, $planCode]
        );
        if ($row === null) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'reference_id' => (string) $row['reference_id'],
            'amount' => (int) $row['amount'],
            'status' => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * Satu-satunya pintu masuk perubahan paket dari sisi tenant.
     *
     * Aturan:
     *  - Turun paket (termasuk ke Free) langsung berlaku, tanpa pembayaran.
     *  - Naik paket / perpanjangan paket berbayar hanya diaktifkan lewat
     *    `payment_logs` (diverifikasi admin) atau webhook gateway, kecuali
     *    setting `billing.self_service_upgrade` dinyalakan operator.
     *  - Uji coba gratis hanya sekali per akun (`users.trial_used_at`).
     *
     * @return array<string, mixed> `mode` = already_active|downgrade|trial|self_service|payment_required
     */
    public static function requestPlanChange(int $userId, string $newPlanCode, bool $useTrial = false): array
    {
        $plans = Config::plans();
        $newPlanCode = strtolower(trim($newPlanCode));
        if (!isset($plans[$newPlanCode]) || self::isUnlimitedPlan($plans[$newPlanCode])) {
            throw new \InvalidArgumentException(I18n::t('Unknown plan: ') . $newPlanCode);
        }
        if (self::isAdminUser($userId)) {
            throw new \DomainException(I18n::t('Superadmin accounts always use the unlimited plan and are never billed.'));
        }

        $current = self::ensureUserBilling($userId);
        $currentCode = (string) ($current['plan']['code'] ?? 'free');
        $sub = $current['subscription'] ?? [];
        $subStatus = (string) ($sub['status'] ?? 'active');
        $newPlan = $plans[$newPlanCode];

        $result = [
            'mode' => 'already_active',
            'current_plan' => $currentCode,
            'plan_code' => $newPlanCode,
            'plan_name' => (string) $newPlan['name'],
            'amount_idr' => (int) $newPlan['price_idr'],
            'status' => $subStatus,
            'changed' => false,
            'payment_required' => false,
            'trial_available' => self::trialAvailable($userId),
            'trial_days' => self::trialDays(),
            'trial_ends_at' => null,
            'pending_payment' => self::pendingPaymentFor($userId, $newPlanCode),
            'locked_domains' => 0,
            'downgrade_pending_selection' => false,
            'message' => '',
        ];

        // Paket yang sama dan periodenya masih berjalan → tidak ada yang perlu diubah.
        if ($newPlanCode === $currentCode && $newPlanCode !== 'free' && in_array($subStatus, ['active', 'trial'], true)) {
            $endTs = strtotime((string) ($sub['current_period_end'] ?? '') . ' UTC') ?: 0;
            if ($endTs > time()) {
                return array_merge($result, ['message' => I18n::t('This plan is already active.')]);
            }
        }

        // Sudah di Free dan tetap memilih Free -> tidak ada perubahan.
        if ($newPlanCode === 'free' && $currentCode === 'free') {
            return array_merge($result, ['message' => I18n::t('This plan is already active.')]);
        }

        // Permintaan uji coba yang tidak lagi tersedia selalu ditolak, apa pun arah paketnya.
        if ($useTrial && !self::trialAvailable($userId)) {
            throw new \DomainException(I18n::t('The one-time free trial for this account has already been used.'));
        }

        $isDowngrade = self::planRank($newPlanCode) < self::planRank($currentCode);
        $leavingPaidPlan = $newPlanCode === 'free' && $currentCode !== 'free';
        // Selama masa uji coba, berpindah ke paket berbayar lain bukan "turun paket":
        // tanpa aturan ini, trial Premium bisa dipakai untuk mendapat Starter aktif
        // 30 hari gratis. Batal ke Free tetap boleh kapan saja.
        $trialSwitchToPaid = $subStatus === 'trial' && $newPlanCode !== 'free';

        // 1. Turun paket & pembatalan ke Free: langsung berlaku.
        if (($isDowngrade || $leavingPaidPlan) && !$trialSwitchToPaid) {
            $res = self::changePlan($userId, $newPlanCode, 'active');
            AuditLogger::log($userId, 'subscription.plan_downgraded', [
                'from_plan' => $currentCode,
                'to_plan' => $newPlanCode,
                'source' => 'self_service',
                'locked_domains' => (int) ($res['locked_domains'] ?? 0),
            ]);
            return array_merge($result, [
                'mode' => 'downgrade',
                'status' => 'active',
                'changed' => true,
                'pending_payment' => null,
                'locked_domains' => (int) ($res['locked_domains'] ?? 0),
                'downgrade_pending_selection' => (bool) ($res['downgrade_pending_selection'] ?? false),
                'message' => I18n::t('The plan was switched. Paid features are activated only after payment.'),
            ]);
        }

        // 2. Uji coba gratis (sekali per akun).
        if ($useTrial) {
            $days = self::trialDays();
            $now = Database::nowUtc();
            self::changePlan($userId, $newPlanCode, 'trial', null, $days);
            Database::execute('UPDATE users SET trial_used_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $userId]);
            $trialEnd = Database::fetchValue('SELECT current_period_end FROM subscriptions WHERE user_id = ?', [$userId]);
            AuditLogger::log($userId, 'subscription.trial_started', [
                'from_plan' => $currentCode,
                'to_plan' => $newPlanCode,
                'days' => $days,
                'trial_ends_at' => $trialEnd,
            ]);
            NotificationService::push(
                $userId,
                null,
                'trial_started',
                'info',
                I18n::t('Free trial started'),
                I18n::t(
                    'Your :plan trial is active for :days days. Paid activation requires a verified payment afterwards.',
                    ['plan' => (string) $newPlan['name'], 'days' => $days]
                )
            );
            return array_merge($result, [
                'mode' => 'trial',
                'status' => 'trial',
                'changed' => true,
                'trial_available' => false,
                'trial_days' => $days,
                'trial_ends_at' => $trialEnd === null ? null : (string) $trialEnd,
                'pending_payment' => null,
                'message' => I18n::t('Trial activated.'),
            ]);
        }

        // 3. Operator membuka peralihan mandiri (demo / instalasi internal).
        if (self::selfServiceUpgradeAllowed()) {
            self::changePlan($userId, $newPlanCode, 'active');
            AuditLogger::log($userId, 'subscription.self_service_activated', [
                'from_plan' => $currentCode,
                'to_plan' => $newPlanCode,
                'amount_idr' => (int) $newPlan['price_idr'],
            ]);
            return array_merge($result, [
                'mode' => 'self_service',
                'status' => 'active',
                'changed' => true,
                'message' => I18n::t('The plan was switched.'),
            ]);
        }

        // 4. Default aman: aktivasi hanya lewat payment_logs / webhook.
        AuditLogger::log($userId, 'subscription.upgrade_requires_payment', [
            'from_plan' => $currentCode,
            'to_plan' => $newPlanCode,
            'amount_idr' => (int) $newPlan['price_idr'],
            'pending_reference' => $result['pending_payment']['reference_id'] ?? null,
        ]);
        return array_merge($result, [
            'mode' => 'payment_required',
            'payment_required' => true,
            'message' => I18n::t('Paid plans activate only after the payment is verified.'),
        ]);
    }

    /**
     * Invariant #6: Deterministic Downgrade Rule.
     * Keeps the oldest max_domains active (`created_at ASC, id ASC`) and locks excess domains
     * while enabling interactive domain selection in dashboard.
     */
    public static function enforceDowngradeDomainLimit(int $userId, string $newPlanCode, ?string $downgradedFrom = null): int
    {
        $plan = Config::plan($newPlanCode);
        $maxDomains = (int) $plan['max_domains'];
        $now = Database::nowUtc();

        $activeSites = Database::fetchAll(
            'SELECT id, domain, created_at FROM sites WHERE user_id = ? AND is_active = 1 AND is_locked = 0 ORDER BY created_at ASC, id ASC',
            [$userId]
        );

        $locked = 0;
        if (count($activeSites) > $maxDomains) {
            $excess = array_slice($activeSites, $maxDomains);
            foreach ($excess as $site) {
                Database::execute(
                    'UPDATE sites SET is_active = 0, is_locked = 1, archive_reason = ?, updated_at = ? WHERE id = ?',
                    ["Dikunci otomatis: melebihi batas {$plan['name']} (maks {$maxDomains} domain). Pilih domain aktif di menu Billing.", $now, (int) $site['id']]
                );
                $locked++;
            }
            Database::execute(
                'UPDATE subscriptions SET downgrade_pending_selection = 1, downgraded_from = ?, updated_at = ? WHERE user_id = ?',
                [$downgradedFrom, $now, $userId]
            );
            NotificationService::push(
                $userId,
                null,
                'downgrade_domains_locked',
                'warning',
                I18n::t('Domain adjustment after plan change'),
                "Paket {$plan['name']} membatasi maksimal {$maxDomains} domain aktif. {$locked} domain berlebih telah dikunci sementara. Silakan pilih domain mana yang ingin tetap aktif dan mana yang diarsipkan."
            );
        }
        return $locked;
    }

    /**
     * Interactive Downgrade Rule flow: user explicitly chooses which domains stay active and which are archived/locked.
     * @param list<int> $keepSiteIds
     * @return array<string, mixed>
     */
    public static function resolveDowngradeDomainSelection(int $userId, array $keepSiteIds): array
    {
        $billing = self::ensureUserBilling($userId);
        $plan = $billing['plan'];
        $maxDomains = (int) $plan['max_domains'];
        $keepUnique = array_values(array_unique(array_map('intval', $keepSiteIds)));

        if (count($keepUnique) > $maxDomains) {
            throw new \InvalidArgumentException("Paket {$plan['name']} hanya mengizinkan maksimal {$maxDomains} domain aktif.");
        }
        if (count($keepUnique) < 1) {
            throw new \InvalidArgumentException(I18n::t('Choose at least 1 domain to stay active.'));
        }

        $allSites = Database::fetchAll('SELECT id, domain FROM sites WHERE user_id = ? ORDER BY created_at ASC, id ASC', [$userId]);
        $ownedIds = array_map(static fn(array $r): int => (int) $r['id'], $allSites);
        foreach ($keepUnique as $id) {
            if (!in_array($id, $ownedIds, true)) {
                throw new \InvalidArgumentException(I18n::t('The selected domain was not found on your account.'));
            }
        }

        $now = Database::nowUtc();
        $activated = [];
        $archived = [];

        foreach ($allSites as $site) {
            $sid = (int) $site['id'];
            if (in_array($sid, $keepUnique, true)) {
                Database::execute(
                    'UPDATE sites SET is_active = 1, is_locked = 0, archive_reason = NULL, updated_at = ? WHERE id = ?',
                    [$now, $sid]
                );
                $activated[] = $site['domain'];
            } else {
                Database::execute(
                    'UPDATE sites SET is_active = 0, is_locked = 1, archive_reason = ?, updated_at = ? WHERE id = ?',
                    ["Diarsipkan sesuai pilihan downgrade paket {$plan['name']}.", $now, $sid]
                );
                $archived[] = $site['domain'];
            }
        }

        Database::execute(
            'UPDATE subscriptions SET downgrade_pending_selection = 0, updated_at = ? WHERE user_id = ?',
            [$now, $userId]
        );

        AuditLogger::log($userId, 'subscription.downgrade_domains_selected', [
            'plan' => $plan['code'],
            'active_domains' => $activated,
            'archived_domains' => $archived,
        ]);

        return [
            'active_domains' => $activated,
            'archived_domains' => $archived,
            'max_domains' => $maxDomains,
        ];
    }

    public static function handleSubscriptionExpired(int $userId): void
    {
        if (self::isAdminUser($userId)) {
            return; // superadmin tidak pernah diturunkan ke Free oleh cron
        }
        $sub = Database::fetchOne('SELECT * FROM subscriptions WHERE user_id = ?', [$userId]);
        if ($sub === null) {
            return;
        }
        $oldPlan = (string) $sub['plan_code'];
        $now = Database::nowUtc();
        Database::execute(
            'UPDATE subscriptions SET status = \'expired\', updated_at = ? WHERE user_id = ?',
            [$now, $userId]
        );
        self::changePlan($userId, 'free', 'expired', $oldPlan);
        NotificationService::push(
            $userId,
            null,
            'subscription_expired',
            'warning',
            I18n::t('Subscription expired — switched to the Free plan'),
            "Masa aktif paket " . Config::plan($oldPlan)['name'] . " telah berakhir dan akun otomatis beralih ke paket Free."
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function processExpiredSubscriptions(): int
    {
        $now = Database::nowUtc();
        $expiredRows = Database::fetchAll(
            "SELECT s.user_id FROM subscriptions s
             JOIN users u ON u.id = s.user_id
             WHERE s.plan_code != 'free' AND s.status IN ('trial', 'active')
               AND s.current_period_end < ? AND u.is_admin = 0",
            [$now]
        );
        $count = 0;
        foreach ($expiredRows as $row) {
            self::handleSubscriptionExpired((int) $row['user_id']);
            $count++;
        }

        // Mark overdue active/trial past_due if grace_until passed
        $pastDueExpired = Database::fetchAll(
            "SELECT user_id FROM subscriptions WHERE status = 'past_due' AND grace_until IS NOT NULL AND grace_until < ?",
            [$now]
        );
        foreach ($pastDueExpired as $row) {
            self::handleSubscriptionExpired((int) $row['user_id']);
            $count++;
        }

        // Update usage_monthly statuses whose grace ended
        $graceRows = Database::fetchAll(
            "SELECT id, user_id FROM usage_monthly WHERE status = 'grace' AND grace_ends_at IS NOT NULL AND grace_ends_at < ?",
            [$now]
        );
        foreach ($graceRows as $g) {
            Database::execute('UPDATE usage_monthly SET status = \'paused\', updated_at = ? WHERE id = ?', [$now, (int) $g['id']]);
            NotificationService::push(
                (int) $g['user_id'],
                null,
                'quota_paused',
                'critical',
                'Pencatatan Dijeda (Grace Period Berakhir)',
                I18n::t('The monthly quota grace period has ended. Ingestion is paused until you upgrade or the month rolls over.')
            );
            $count++;
        }

        return $count;
    }

    public static function planRank(string $code): int
    {
        return match ($code) {
            self::UNLIMITED_CODE => 4,
            'premium' => 3,
            'starter' => 2,
            default => 1,
        };
    }

    private static function recomputeUsageStatus(int $used, int $limit, ?string $graceStart, ?string $graceEnd): string
    {
        if ($used < $limit) {
            return ($limit > 0 && $used >= ($limit * 0.8)) ? 'warning_80' : 'ok';
        }
        if ($graceEnd !== null) {
            $ts = strtotime($graceEnd . ' UTC') ?: 0;
            if ($ts > 0 && time() <= $ts) {
                return 'grace';
            }
            return 'paused';
        }
        return 'ok';
    }
}
