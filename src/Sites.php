<?php
declare(strict_types=1);

namespace From;

final class Sites
{
    public static function allForUser(int $userId): array
    {
        return Database::all(
            'SELECT * FROM sites WHERE user_id = ? ORDER BY is_active DESC, created_at DESC, id DESC',
            [$userId]
        );
    }

    public static function activeCount(int $userId): int
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM sites WHERE user_id = ? AND is_active = 1', [$userId]);
    }

    public static function find(int $userId, int $siteId): ?array
    {
        return Database::one('SELECT * FROM sites WHERE id = ? AND user_id = ?', [$siteId, $userId]);
    }

    public static function byKey(string $siteKey): ?array
    {
        if (!preg_match('/^[A-Za-z0-9]{16}$/', $siteKey)) {
            return null;
        }
        return Database::one('SELECT * FROM sites WHERE site_key = ? AND is_active = 1', [$siteKey]);
    }

    public static function validTimezone(string $tz): bool
    {
        return in_array($tz, timezone_identifiers_list(), true);
    }

    public static function create(int $userId, string $domain, string $planCode, string $timezone = 'Asia/Jakarta'): array
    {
        $domain = Security::normalizeDomain($domain);
        if ($domain === null) {
            return ['ok' => false, 'message' => 'Domain tidak valid (contoh: contoh.com).'];
        }
        if (!self::validTimezone($timezone)) {
            return ['ok' => false, 'message' => 'Zona waktu tidak dikenal.'];
        }
        $limit = (int) Plans::get($planCode)['max_sites'];
        if (self::activeCount($userId) >= $limit) {
            return ['ok' => false, 'message' => "Batas {$limit} domain aktif pada paket ini tercapai. Upgrade paket atau arsipkan domain lain."];
        }
        if (Database::scalar('SELECT 1 FROM sites WHERE user_id = ? AND domain = ?', [$userId, $domain])) {
            return ['ok' => false, 'message' => 'Domain sudah terdaftar di akun Anda.'];
        }
        do {
            $key = Security::siteKey();
        } while (Database::scalar('SELECT 1 FROM sites WHERE site_key = ?', [$key]));

        $id = Database::insert('sites', [
            'user_id'            => $userId,
            'site_key'           => $key,
            'domain'             => $domain,
            'timezone'           => $timezone,
            'is_active'          => 1,
            'self_exclude_token' => Security::randomToken(24),
        ]);
        AuditLog::record('site.create', ['site_id' => $id, 'domain' => $domain], $userId);
        return ['ok' => true, 'site_id' => $id, 'site_key' => $key];
    }

    public static function update(int $userId, int $siteId, string $domain, string $timezone): array
    {
        $site = self::find($userId, $siteId);
        if (!$site) {
            return ['ok' => false, 'message' => 'Domain tidak ditemukan.'];
        }
        $domain = Security::normalizeDomain($domain);
        if ($domain === null) {
            return ['ok' => false, 'message' => 'Domain tidak valid.'];
        }
        if (!self::validTimezone($timezone)) {
            return ['ok' => false, 'message' => 'Zona waktu tidak dikenal.'];
        }
        if (Database::scalar('SELECT 1 FROM sites WHERE user_id = ? AND domain = ? AND id <> ?', [$userId, $domain, $siteId])) {
            return ['ok' => false, 'message' => 'Domain sudah terdaftar di akun Anda.'];
        }
        Database::q('UPDATE sites SET domain = ?, timezone = ? WHERE id = ? AND user_id = ?', [
            $domain, $timezone, $siteId, $userId,
        ]);
        AuditLog::record('site.update', ['site_id' => $siteId, 'domain' => $domain, 'timezone' => $timezone], $userId);
        return ['ok' => true];
    }

    public static function setActive(int $userId, int $siteId, bool $active, string $planCode): array
    {
        $site = self::find($userId, $siteId);
        if (!$site) {
            return ['ok' => false, 'message' => 'Domain tidak ditemukan.'];
        }
        if ($active && !(bool) $site['is_active']) {
            $limit = (int) Plans::get($planCode)['max_sites'];
            if (self::activeCount($userId) >= $limit) {
                return ['ok' => false, 'message' => "Aktivasi ditolak: paket hanya mengizinkan {$limit} domain aktif. Pilih domain yang ingin dipertahankan."];
            }
        }
        Database::q('UPDATE sites SET is_active = ?, archived_at = ? WHERE id = ? AND user_id = ?', [
            $active ? 1 : 0,
            $active ? null : Database::now(),
            $siteId, $userId,
        ]);
        AuditLog::record($active ? 'site.activate' : 'site.archive', [
            'site_id' => $siteId, 'domain' => $site['domain'],
        ], $userId);
        return ['ok' => true];
    }

    public static function delete(int $userId, int $siteId): array
    {
        $site = self::find($userId, $siteId);
        if (!$site) {
            return ['ok' => false, 'message' => 'Domain tidak ditemukan.'];
        }
        $tables = [
            'raw_events', 'daily_site_stats', 'daily_dimension_stats',
            'uptime_checks', 'uptime_incidents', 'security_audits', 'seo_audits', 'share_links',
        ];
        foreach ($tables as $t) {
            Database::q('DELETE FROM `' . $t . '` WHERE site_id = ?', [$siteId]);
        }
        Database::q('DELETE FROM alert_deliveries WHERE site_id = ?', [$siteId]);
        Database::q('DELETE FROM sites WHERE id = ? AND user_id = ?', [$siteId, $userId]);
        AuditLog::record('site.delete', ['site_id' => $siteId, 'domain' => $site['domain']], $userId);
        return ['ok' => true];
    }

    /** Alur deterministik pasca-downgrade: pilih domain yang tetap aktif. */
    public static function selectActive(int $userId, array $keepIds, string $planCode): array
    {
        $limit = (int) Plans::get($planCode)['max_sites'];
        $keepIds = array_values(array_unique(array_map('intval', $keepIds)));
        if (count($keepIds) > $limit) {
            return ['ok' => false, 'message' => "Maksimal {$limit} domain aktif untuk paket ini."];
        }
        $owned = array_map('intval', array_column(
            Database::all('SELECT id FROM sites WHERE user_id = ?', [$userId]),
            'id'
        ));
        foreach ($keepIds as $id) {
            if (!in_array($id, $owned, true)) {
                return ['ok' => false, 'message' => 'Ada domain yang bukan milik akun ini.'];
            }
        }
        $now = Database::now();
        $archived = [];
        foreach ($owned as $id) {
            $active = in_array($id, $keepIds, true) ? 1 : 0;
            Database::q('UPDATE sites SET is_active = ?, archived_at = ? WHERE id = ?', [
                $active, $active ? null : $now, $id,
            ]);
            if (!$active) {
                $archived[] = $id;
            }
        }
        AuditLog::record('site.select_active', ['kept' => $keepIds, 'archived' => $archived], $userId);
        return ['ok' => true, 'archived' => $archived];
    }

    public static function snippet(array $site): string
    {
        return '<script defer data-site-id="' . e($site['site_key']) . '" src="'
             . e(from_url('t.js')) . '"></script>';
    }

    /** Tag opt-out self-exclusion untuk dipasang di browser pemilik domain. */
    public static function optOutTag(array $site): string
    {
        return '<script>try{localStorage.setItem("from_se_' . e($site['site_key']) . '","' . e($site['self_exclude_token']) . '")}catch(e){}</script>';
    }

    public static function shareLinks(int $userId): array
    {
        return Database::all(
            'SELECT sl.*, s.domain FROM share_links sl JOIN sites s ON s.id = sl.site_id
             WHERE sl.user_id = ? AND sl.revoked_at IS NULL ORDER BY sl.created_at DESC',
            [$userId]
        );
    }

    public static function createShareLink(int $userId, int $siteId, string $label, string $planCode): array
    {
        $site = self::find($userId, $siteId);
        if (!$site || !(bool) $site['is_active']) {
            return ['ok' => false, 'message' => 'Domain aktif tidak ditemukan.'];
        }
        $limit = (int) Plans::get($planCode)['share_links'];
        $used = (int) Database::scalar('SELECT COUNT(*) FROM share_links WHERE user_id = ? AND revoked_at IS NULL', [$userId]);
        if ($limit <= 0 || $used >= $limit) {
            return ['ok' => false, 'message' => 'Paket Anda tidak menyediakan share link tambahan. Upgrade untuk menambah.'];
        }
        $token = Security::randomToken(20); // 40 char
        $id = Database::insert('share_links', [
            'site_id' => $siteId, 'user_id' => $userId, 'token' => $token,
            'label'   => substr(trim($label) ?: $site['domain'], 0, 100),
        ]);
        AuditLog::record('share_link.create', ['id' => $id, 'site_id' => $siteId], $userId);
        return ['ok' => true, 'url' => from_url('share/' . $token), 'token' => $token];
    }

    public static function revokeShareLink(int $userId, int $id): array
    {
        $row = Database::one('SELECT id FROM share_links WHERE id = ? AND user_id = ?', [$id, $userId]);
        if (!$row) {
            return ['ok' => false, 'message' => 'Share link tidak ditemukan.'];
        }
        Database::q('UPDATE share_links SET revoked_at = ? WHERE id = ?', [Database::now(), $id]);
        AuditLog::record('share_link.revoke', ['id' => $id], $userId);
        return ['ok' => true];
    }

    public static function shareByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return null;
        }
        return Database::one(
            'SELECT sl.*, s.domain, s.site_key, s.timezone, u.plan_code FROM share_links sl
             JOIN sites s ON s.id = sl.site_id JOIN users u ON u.id = sl.user_id
             WHERE sl.token = ? AND sl.revoked_at IS NULL',
            [$token]
        );
    }
}
