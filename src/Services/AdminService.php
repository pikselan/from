<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\I18n;
use From\Core\Database;

/**
 * AdminService — Back-office / Superadmin operations.
 *
 * Semua method di sini HANYA boleh dipanggil setelah pemanggil memastikan
 * pengguna berstatus superadmin (lihat AuthService::requireAdmin()). Setiap aksi
 * mutasi menulis jejak ke audit_logs dengan actor = id superadmin.
 */
final class AdminService
{
    public const USER_STATUSES = ['active', 'suspended', 'pending'];
    public const PLANS = ['free', 'starter', 'premium'];
    public const PAGE_SIZE = 20;

    /**
     * @param array<string, mixed>|null $user
     */
    public static function isAdmin(?array $user): bool
    {
        return $user !== null && (int) ($user['is_admin'] ?? 0) === 1;
    }

    public static function adminCount(): int
    {
        return (int) Database::fetchValue("SELECT COUNT(*) FROM users WHERE is_admin = 1 AND status = 'active'");
    }

    /**
     * Ringkasan metrik platform untuk halaman /admin.
     * @return array<string, mixed>
     */
    public static function overview(): array
    {
        $todayStart = gmdate('Y-m-d 00:00:00');
        $weekAgo = Database::utcNowMinusDays(7);
        $monthAgo = Database::utcNowMinusDays(30);
        $monthStart = gmdate('Y-m-01 00:00:00');

        $planCounts = [];
        foreach (Database::fetchAll('SELECT plan_code, COUNT(*) AS total FROM users GROUP BY plan_code') as $row) {
            $planCounts[(string) $row['plan_code']] = (int) $row['total'];
        }
        foreach (array_keys(Config::plans()) as $planCode) {
            $planCounts[$planCode] = $planCounts[$planCode] ?? 0;
        }

        $revenue = (int) Database::fetchValue(
            "SELECT COALESCE(SUM(amount), 0) FROM payment_logs WHERE status = 'paid' AND created_at >= ?",
            [$monthStart]
        );

        return [
            'users_total' => (int) Database::fetchValue('SELECT COUNT(*) FROM users'),
            'users_active' => (int) Database::fetchValue("SELECT COUNT(*) FROM users WHERE status = 'active'"),
            'users_suspended' => (int) Database::fetchValue("SELECT COUNT(*) FROM users WHERE status = 'suspended'"),
            'users_new_7d' => (int) Database::fetchValue('SELECT COUNT(*) FROM users WHERE created_at >= ?', [$weekAgo]),
            'users_new_30d' => (int) Database::fetchValue('SELECT COUNT(*) FROM users WHERE created_at >= ?', [$monthAgo]),
            'admins' => self::adminCount(),
            'sites_total' => (int) Database::fetchValue('SELECT COUNT(*) FROM sites'),
            'sites_active' => (int) Database::fetchValue('SELECT COUNT(*) FROM sites WHERE is_active = 1 AND is_locked = 0'),
            'sites_locked' => (int) Database::fetchValue('SELECT COUNT(*) FROM sites WHERE is_locked = 1'),
            'pageviews_today' => (int) Database::fetchValue('SELECT COUNT(*) FROM raw_events WHERE created_at >= ?', [$todayStart]),
            'pageviews_7d' => (int) Database::fetchValue('SELECT COUNT(*) FROM raw_events WHERE created_at >= ?', [$weekAgo]),
            'last_event_at' => (string) (Database::fetchValue('SELECT MAX(created_at) FROM raw_events') ?? '—'),
            'plan_counts' => $planCounts,
            'revenue_month' => $revenue,
            'payments_pending' => (int) Database::fetchValue("SELECT COUNT(*) FROM payment_logs WHERE status = 'pending'"),
            'incidents_open' => (int) Database::fetchValue('SELECT COUNT(*) FROM uptime_incidents WHERE is_open = 1'),
            'checks_24h' => (int) Database::fetchValue('SELECT COUNT(*) FROM uptime_checks WHERE checked_at >= ?', [Database::utcNowMinusDays(1)]),
            'audits_24h' => (int) Database::fetchValue('SELECT COUNT(*) FROM seo_audits WHERE checked_at >= ?', [Database::utcNowMinusDays(1)])
                + (int) Database::fetchValue('SELECT COUNT(*) FROM security_audits WHERE checked_at >= ?', [Database::utcNowMinusDays(1)]),
            'share_links_active' => (int) Database::fetchValue('SELECT COUNT(*) FROM share_links WHERE is_active = 1'),
            'cron' => self::cronHealth(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function cronHealth(): array
    {
        return Database::fetchAll('SELECT * FROM cron_state ORDER BY task_name ASC');
    }

    /**
     * Daftar tenant dengan pencarian, filter, dan paginasi.
     * @param array{q?: string, plan?: string, status?: string, page?: int} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per_page: int}
     */
    public static function listUsers(array $filters = []): array
    {
        $where = ['1 = 1'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            // Wildcard karakter dibuang agar pencarian aman di MySQL maupun SQLite
            // tanpa klausa ESCAPE yang sintaksnya berbeda antar engine.
            $needle = str_replace(['%', '_'], ' ', mb_substr($q, 0, 100));
            $where[] = '(u.email LIKE ? OR u.name LIKE ?)';
            $params[] = '%' . $needle . '%';
            $params[] = '%' . $needle . '%';
        }
        $plan = (string) ($filters['plan'] ?? '');
        if (in_array($plan, self::PLANS, true)) {
            $where[] = 'u.plan_code = ?';
            $params[] = $plan;
        }
        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, self::USER_STATUSES, true)) {
            $where[] = 'u.status = ?';
            $params[] = $status;
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) Database::fetchValue('SELECT COUNT(*) FROM users u WHERE ' . $whereSql, $params);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * self::PAGE_SIZE;

        $rows = Database::fetchAll(
            'SELECT u.id, u.name, u.email, u.plan_code, u.status, u.is_admin, u.created_at,
                    (SELECT COUNT(*) FROM sites s WHERE s.user_id = u.id) AS sites_count,
                    (SELECT COUNT(*) FROM sites s WHERE s.user_id = u.id AND s.is_locked = 1) AS sites_locked,
                    (SELECT MAX(a.created_at) FROM audit_logs a WHERE a.user_id = u.id AND a.action = \'user.login\') AS last_login,
                    (SELECT COUNT(*) FROM raw_events r JOIN sites s2 ON s2.id = r.site_id WHERE s2.user_id = u.id AND r.created_at >= ?) AS events_7d
             FROM users u
             WHERE ' . $whereSql . '
             ORDER BY u.created_at DESC, u.id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset,
            array_merge([Database::utcNowMinusDays(7)], $params)
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => self::PAGE_SIZE];
    }

    /**
     * Detail satu tenant (profil, langganan, situs, pembayaran, audit terakhir).
     * @return array<string, mixed>|null
     */
    public static function getUser(int $userId): ?array
    {
        $user = Database::fetchOne('SELECT * FROM users WHERE id = ?', [$userId]);
        if ($user === null) {
            return null;
        }
        $billing = SubscriptionService::ensureUserBilling($userId);

        return [
            'user' => $user,
            'subscription' => $billing['subscription'],
            'plan' => $billing['plan'],
            'usage' => $billing['usage'],
            'sites' => Database::fetchAll(
                'SELECT s.*, (SELECT COUNT(*) FROM raw_events r WHERE r.site_id = s.id) AS events_total
                 FROM sites s WHERE s.user_id = ? ORDER BY s.is_active DESC, s.id ASC',
                [$userId]
            ),
            'payments' => Database::fetchAll(
                'SELECT * FROM payment_logs WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 10',
                [$userId]
            ),
            'team' => Database::fetchAll(
                'SELECT invited_email, role, status, created_at FROM team_members WHERE owner_user_id = ? ORDER BY id ASC',
                [$userId]
            ),
            'audit' => Database::fetchAll(
                'SELECT action, ip_address, meta_json, created_at FROM audit_logs WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 20',
                [$userId]
            ),
            'api_keys' => Database::fetchAll(
                'SELECT id, name, key_prefix, last_used_at, revoked_at, created_at FROM api_keys WHERE user_id = ? ORDER BY id DESC',
                [$userId]
            ),
        ];
    }

    /**
     * Aktifkan / tangguhkan akun. Menangguhkan akun otomatis mencabut API key Premium
     * dan memblokir sesi berikutnya (AuthService::currentUser() memfilter status).
     * @return array{ok: bool, error?: string}
     */
    public static function setUserStatus(int $adminId, int $userId, string $status): array
    {
        if (!in_array($status, self::USER_STATUSES, true)) {
            return ['ok' => false, 'error' => I18n::t('Unknown account status.')];
        }
        $target = Database::fetchOne('SELECT id, email, status, is_admin FROM users WHERE id = ?', [$userId]);
        if ($target === null) {
            return ['ok' => false, 'error' => I18n::t('Account not found.')];
        }
        if ($userId === $adminId && $status !== 'active') {
            return ['ok' => false, 'error' => I18n::t('You cannot deactivate your own account.')];
        }
        if ((int) $target['is_admin'] === 1 && $status !== 'active' && self::adminCount() <= 1) {
            return ['ok' => false, 'error' => I18n::t('At least one active superadmin must remain.')];
        }
        if ((string) $target['status'] === $status) {
            return ['ok' => true];
        }

        Database::execute('UPDATE users SET status = ?, updated_at = ? WHERE id = ?', [$status, Database::nowUtc(), $userId]);
        if ($status !== 'active') {
            Database::execute('UPDATE api_keys SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', [Database::nowUtc(), $userId]);
        }
        AuditLogger::log($adminId, 'admin.user_status_changed', [
            'target_user_id' => $userId,
            'target_email' => (string) $target['email'],
            'from' => (string) $target['status'],
            'to' => $status,
        ]);

        return ['ok' => true];
    }

    /**
     * Ubah paket langganan tenant secara manual (mis. hasil verifikasi transfer manual).
     * @return array{ok: bool, error?: string}
     */
    public static function setUserPlan(int $adminId, int $userId, string $plan): array
    {
        if (!in_array($plan, self::PLANS, true)) {
            return ['ok' => false, 'error' => I18n::t('Unknown plan.')];
        }
        $target = Database::fetchOne('SELECT id, email, plan_code, is_admin FROM users WHERE id = ?', [$userId]);
        if ($target === null) {
            return ['ok' => false, 'error' => I18n::t('Account not found.')];
        }
        // Superadmin selalu unlimited dan bebas tagihan: paketnya tidak boleh diubah
        // lewat konsol, supaya tidak pernah ada invoice bulanan untuk akun internal.
        if ((int) ($target['is_admin'] ?? 0) === 1) {
            return ['ok' => false, 'error' => I18n::t('Superadmin accounts always use the unlimited plan and are never billed.')];
        }
        if ((string) $target['plan_code'] === $plan) {
            return ['ok' => true];
        }

        SubscriptionService::changePlan($userId, $plan, 'active');
        AuditLogger::log($adminId, 'admin.user_plan_changed', [
            'target_user_id' => $userId,
            'target_email' => (string) $target['email'],
            'from' => (string) $target['plan_code'],
            'to' => $plan,
        ]);

        return ['ok' => true];
    }

    /**
     * Beri / cabut hak superadmin.
     * @return array{ok: bool, error?: string}
     */
    public static function setUserAdmin(int $adminId, int $userId, bool $grant): array
    {
        $target = Database::fetchOne('SELECT id, email, is_admin FROM users WHERE id = ?', [$userId]);
        if ($target === null) {
            return ['ok' => false, 'error' => I18n::t('Account not found.')];
        }
        if (!$grant && $userId === $adminId) {
            return ['ok' => false, 'error' => I18n::t('You cannot revoke your own superadmin rights.')];
        }
        if (!$grant && (int) $target['is_admin'] === 1 && self::adminCount() <= 1) {
            return ['ok' => false, 'error' => I18n::t('At least one active superadmin must remain.')];
        }
        if ((int) $target['is_admin'] === ($grant ? 1 : 0)) {
            return ['ok' => true];
        }

        Database::execute('UPDATE users SET is_admin = ?, updated_at = ? WHERE id = ?', [$grant ? 1 : 0, Database::nowUtc(), $userId]);
        AuditLogger::log($adminId, $grant ? 'admin.granted' : 'admin.revoked', [
            'target_user_id' => $userId,
            'target_email' => (string) $target['email'],
        ]);

        return ['ok' => true];
    }

    /**
     * @param array{q?: string, status?: string, page?: int} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per_page: int}
     */
    public static function listSites(array $filters = []): array
    {
        $where = ['1 = 1'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $needle = str_replace(['%', '_'], ' ', mb_substr($q, 0, 100));
            $where[] = '(s.domain LIKE ? OR u.email LIKE ? OR s.name LIKE ?)';
            array_push($params, '%' . $needle . '%', '%' . $needle . '%', '%' . $needle . '%');
        }
        $status = (string) ($filters['status'] ?? '');
        if ($status === 'locked') {
            $where[] = 's.is_locked = 1';
        } elseif ($status === 'active') {
            $where[] = 's.is_active = 1 AND s.is_locked = 0';
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) Database::fetchValue('SELECT COUNT(*) FROM sites s JOIN users u ON u.id = s.user_id WHERE ' . $whereSql, $params);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * self::PAGE_SIZE;

        $rows = Database::fetchAll(
            'SELECT s.id, s.domain, s.name, s.is_active, s.is_locked, s.archive_reason, s.uptime_enabled,
                    s.created_at, u.id AS user_id, u.email AS user_email, u.plan_code,
                    (SELECT COUNT(*) FROM raw_events r WHERE r.site_id = s.id AND r.created_at >= ?) AS events_7d,
                    (SELECT COUNT(*) FROM raw_events r WHERE r.site_id = s.id) AS events_total
             FROM sites s JOIN users u ON u.id = s.user_id
             WHERE ' . $whereSql . '
             ORDER BY s.created_at DESC, s.id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset,
            array_merge([Database::utcNowMinusDays(7)], $params)
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => self::PAGE_SIZE];
    }

    /**
     * Kunci (arsipkan) atau buka kembali sebuah domain. Domain terkunci ditolak
     * collector dengan 403 dan dilewati cron uptime/audit.
     * @return array{ok: bool, error?: string}
     */
    public static function setSiteLock(int $adminId, int $siteId, bool $lock, string $reason = ''): array
    {
        $site = Database::fetchOne('SELECT id, domain, is_locked FROM sites WHERE id = ?', [$siteId]);
        if ($site === null) {
            return ['ok' => false, 'error' => I18n::t('Domain not found.')];
        }
        $reason = trim($reason);
        if (mb_strlen($reason) > 180) {
            return ['ok' => false, 'error' => I18n::t('The reason must be at most 180 characters.')];
        }
        if ((int) $site['is_locked'] === ($lock ? 1 : 0)) {
            return ['ok' => true];
        }

        $now = Database::nowUtc();
        if ($lock) {
            Database::execute(
                'UPDATE sites SET is_active = 0, is_locked = 1, archive_reason = ?, updated_at = ? WHERE id = ?',
                ['admin_lock' . ($reason !== '' ? ': ' . $reason : ''), $now, $siteId]
            );
        } else {
            Database::execute(
                'UPDATE sites SET is_active = 1, is_locked = 0, archive_reason = NULL, updated_at = ? WHERE id = ?',
                [$now, $siteId]
            );
        }
        AuditLogger::log($adminId, $lock ? 'admin.site_locked' : 'admin.site_unlocked', [
            'site_id' => $siteId,
            'domain' => (string) $site['domain'],
            'reason' => $reason,
        ]);

        return ['ok' => true];
    }

    /**
     * Catat pembayaran manual dari panel admin (transfer/QRIS yang sudah diterima,
     * atau tagihan pending yang menunggu verifikasi).
     * @param array{user_email?: string, plan_code?: string, amount?: mixed, payment_method?: string, reference_id?: string, notes?: string, status?: string} $data
     * @return array{ok: bool, error?: string, payment?: array<string, mixed>}
     */
    public static function createPayment(int $adminId, array $data): array
    {
        $email = strtolower(trim((string) ($data['user_email'] ?? '')));
        $user = $email !== '' ? Database::fetchOne('SELECT id, email, plan_code, is_admin FROM users WHERE email = ?', [$email]) : null;
        if ($user === null) {
            return ['ok' => false, 'error' => I18n::t('Tenant email not found.')];
        }
        // Akun superadmin tidak pernah ditagih: tolak pembuatan invoice/tagihan.
        if ((int) ($user['is_admin'] ?? 0) === 1) {
            return ['ok' => false, 'error' => I18n::t('Superadmin accounts always use the unlimited plan and are never billed.')];
        }
        $plan = strtolower(trim((string) ($data['plan_code'] ?? '')));
        if (!in_array($plan, self::PLANS, true)) {
            return ['ok' => false, 'error' => I18n::t('Unknown plan.')];
        }
        $amount = (int) ($data['amount'] ?? 0);
        if ($amount < 0 || $amount > 1_000_000_000) {
            return ['ok' => false, 'error' => I18n::t('Invalid amount.')];
        }
        if ($amount === 0) {
            $amount = (int) (Config::plan($plan)['price_idr'] ?? 0);
        }
        $status = strtolower(trim((string) ($data['status'] ?? 'pending')));
        if (!in_array($status, ['pending', 'paid', 'failed'], true)) {
            return ['ok' => false, 'error' => I18n::t('Unknown payment status.')];
        }
        $method = mb_substr(trim((string) ($data['payment_method'] ?? 'manual_transfer')), 0, 64) ?: 'manual_transfer';
        $notes = mb_substr(trim((string) ($data['notes'] ?? '')), 0, 250);
        $reference = mb_substr(trim((string) ($data['reference_id'] ?? '')), 0, 100);
        if ($reference === '') {
            $reference = 'ADM-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        }
        if (Database::fetchOne('SELECT id FROM payment_logs WHERE reference_id = ?', [$reference]) !== null) {
            return ['ok' => false, 'error' => I18n::t('That payment reference is already used.')];
        }

        $now = Database::nowUtc();
        Database::execute(
            'INSERT INTO payment_logs (user_id, amount, plan_code, payment_method, reference_id, status, notes, verified_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                (int) $user['id'],
                $amount,
                $plan,
                $method,
                $reference,
                $status,
                $notes !== '' ? $notes : 'Dicatat oleh admin (' . $adminId . ')',
                $status === 'paid' ? $now : null,
                $now,
            ]
        );
        $paymentId = Database::lastInsertId();

        if ($status === 'paid' && (string) SettingsService::get('payment.auto_activate_on_paid', '1') === '1' && $plan !== 'free') {
            SubscriptionService::changePlan((int) $user['id'], $plan, 'active');
        }

        AuditLogger::log($adminId, 'admin.payment_created', [
            'payment_id' => $paymentId,
            'reference_id' => $reference,
            'target_user_id' => (int) $user['id'],
            'plan_code' => $plan,
            'amount' => $amount,
            'status' => $status,
        ]);

        return ['ok' => true, 'payment' => Database::fetchOne('SELECT * FROM payment_logs WHERE id = ?', [$paymentId]) ?? []];
    }

    /**
     * Verifikasi / batalkan pembayaran. Menandai lunas akan mengaktifkan paket
     * tenant bila setting payment.auto_activate_on_paid aktif.
     * @return array{ok: bool, error?: string}
     */
    public static function setPaymentStatus(int $adminId, int $paymentId, string $status): array
    {
        if (!in_array($status, ['pending', 'paid', 'failed'], true)) {
            return ['ok' => false, 'error' => I18n::t('Unknown payment status.')];
        }
        $payment = Database::fetchOne('SELECT * FROM payment_logs WHERE id = ?', [$paymentId]);
        if ($payment === null) {
            return ['ok' => false, 'error' => I18n::t('Payment not found.')];
        }
        if ((string) $payment['status'] === $status) {
            return ['ok' => true];
        }

        $now = Database::nowUtc();
        Database::execute(
            'UPDATE payment_logs SET status = ?, verified_at = ? WHERE id = ?',
            [$status, $status === 'paid' ? $now : null, $paymentId]
        );

        $userId = (int) ($payment['user_id'] ?? 0);
        $planCode = (string) $payment['plan_code'];
        if ($userId > 0 && SubscriptionService::isAdminUser($userId)) {
            return ['ok' => false, 'error' => I18n::t('Superadmin accounts always use the unlimited plan and are never billed.')];
        }
        if ($status === 'paid' && $userId > 0 && $planCode !== 'free'
            && (string) SettingsService::get('payment.auto_activate_on_paid', '1') === '1') {
            SubscriptionService::changePlan($userId, $planCode, 'active');
            NotificationService::push(
                $userId,
                null,
                'payment_verified',
                'success',
                I18n::t('Payment verified'),
                I18n::t('Payment ') . (string) $payment['reference_id'] . I18n::t(' has been verified. The ') . ucfirst($planCode) . ' aktif.'
            );
        }

        AuditLogger::log($adminId, 'admin.payment_status_changed', [
            'payment_id' => $paymentId,
            'reference_id' => (string) $payment['reference_id'],
            'from' => (string) $payment['status'],
            'to' => $status,
        ]);

        return ['ok' => true];
    }

    /**
     * @return array{q?: string, status?: string, page?: int}
     */
    public static function listPaymentsFilters(array $filters): array
    {
        return $filters;
    }

    /**
     * @param array{status?: string, page?: int} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per_page: int}
     */
    public static function listPayments(array $filters = []): array
    {
        $where = ['1 = 1'];
        $params = [];
        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, ['pending', 'paid', 'failed', 'refunded'], true)) {
            $where[] = 'p.status = ?';
            $params[] = $status;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $needle = '%' . str_replace(['%', '_'], ' ', mb_substr($q, 0, 100)) . '%';
            $where[] = '(p.reference_id LIKE ? OR u.email LIKE ?)';
            array_push($params, $needle, $needle);
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::fetchValue('SELECT COUNT(*) FROM payment_logs p LEFT JOIN users u ON u.id = p.user_id WHERE ' . $whereSql, $params);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * self::PAGE_SIZE;

        $rows = Database::fetchAll(
            'SELECT p.*, u.email AS user_email
             FROM payment_logs p LEFT JOIN users u ON u.id = p.user_id
             WHERE ' . $whereSql . '
             ORDER BY p.created_at DESC, p.id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset,
            $params
        );
        $summary = [
            'paid_total' => (int) Database::fetchValue("SELECT COALESCE(SUM(amount), 0) FROM payment_logs WHERE status = 'paid'"),
            'pending_total' => (int) Database::fetchValue("SELECT COALESCE(SUM(amount), 0) FROM payment_logs WHERE status = 'pending'"),
            'pending_count' => (int) Database::fetchValue("SELECT COUNT(*) FROM payment_logs WHERE status = 'pending'"),
        ];

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => self::PAGE_SIZE, 'summary' => $summary];
    }

    /**
     * @param array{q?: string, page?: int} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per_page: int}
     */
    public static function listAudit(array $filters = []): array
    {
        $where = ['1 = 1'];
        $params = [];
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $needle = str_replace(['%', '_'], ' ', mb_substr($q, 0, 80));
            $where[] = '(a.action LIKE ? OR u.email LIKE ?)';
            array_push($params, '%' . $needle . '%', '%' . $needle . '%');
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::fetchValue('SELECT COUNT(*) FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE ' . $whereSql, $params);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * self::PAGE_SIZE;

        $rows = Database::fetchAll(
            'SELECT a.id, a.user_id, a.action, a.ip_address, a.meta_json, a.created_at, u.email AS user_email
             FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
             WHERE ' . $whereSql . '
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => self::PAGE_SIZE];
    }
}
