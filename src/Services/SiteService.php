<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Database;
use From\Core\I18n;
use From\Core\Security;

final class SiteService
{
    /**
     * List all domains belonging to tenant owner, enriched with share link & quick health indicator.
     * @return list<array<string, mixed>>
     */
    public static function listSites(int $ownerId): array
    {
        $sites = Database::fetchAll(
            'SELECT * FROM sites WHERE user_id = ? ORDER BY is_active DESC, is_locked ASC, created_at ASC, id ASC',
            [$ownerId]
        );
        $periodYm = SubscriptionService::currentPeriodYm();
        $dateExpr = Database::utcDateExpr('created_at');

        foreach ($sites as &$site) {
            $sid = (int) $site['id'];
            $site['is_active'] = (int) $site['is_active'] === 1;
            $site['is_locked'] = (int) $site['is_locked'] === 1;
            $site['uptime_enabled'] = (int) $site['uptime_enabled'] === 1;

            // Quick monthly pv count for this site
            $site['month_pageviews'] = (int) Database::fetchValue(
                "SELECT COUNT(*) FROM raw_events WHERE site_id = ? AND event_type = 'pageview' AND {$dateExpr} LIKE ?",
                [$sid, $periodYm . '%']
            );

            // Active share link if any
            $share = Database::fetchOne(
                'SELECT token, views_count, watermark_enabled FROM share_links WHERE site_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 1',
                [$sid]
            );
            $site['share_token'] = $share !== null ? (string) $share['token'] : null;
            $site['share_url'] = $share !== null ? rtrim((string) \From\Core\Config::get('app.url'), '/') . '/share/' . $share['token'] : null;

            // Latest uptime status
            $latestUp = Database::fetchOne(
                'SELECT status, http_code, latency_ms, checked_at FROM uptime_checks WHERE site_id = ? ORDER BY id DESC LIMIT 1',
                [$sid]
            );
            $site['latest_uptime'] = $latestUp;
        }
        unset($site);
        return $sites;
    }

    /**
     * Get a single site owned by tenant owner (strict multi-tenant isolation!).
     * @return array<string, mixed>|null
     */
    public static function getOwnedSite(int $ownerId, int $siteId): ?array
    {
        $site = Database::fetchOne('SELECT * FROM sites WHERE id = ? AND user_id = ?', [$siteId, $ownerId]);
        if ($site === null) {
            return null;
        }
        $site['is_active'] = (int) $site['is_active'] === 1;
        $site['is_locked'] = (int) $site['is_locked'] === 1;
        $site['uptime_enabled'] = (int) $site['uptime_enabled'] === 1;
        return $site;
    }

    /**
     * Create a new domain respecting tenant's plan max_domains limit.
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function createSite(int $ownerId, array $data, int $actorUserId): array
    {
        $billing = SubscriptionService::ensureUserBilling($ownerId);
        $plan = $billing['plan'];
        $domain = Security::normalizeDomain((string) ($data['domain'] ?? ''));
        if (!Security::isValidDomain($domain)) {
            throw new \InvalidArgumentException(I18n::t('Invalid domain name. Enter a domain such as example.com.'));
        }

        // Validasi input & duplikat diperiksa lebih dulu supaya tenant dengan paket
        // penuh tidak menerima pesan "batas domain tercapai" saat mengulang domain
        // yang sama (pesan lama menyesatkan).
        $dup = Database::fetchOne('SELECT id FROM sites WHERE user_id = ? AND domain = ?', [$ownerId, $domain]);
        if ($dup !== null) {
            throw new \InvalidArgumentException(I18n::t('That domain is already registered on your account.'));
        }

        $activeCount = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM sites WHERE user_id = ? AND is_active = 1 AND is_locked = 0',
            [$ownerId]
        );

        if ($activeCount >= (int) $plan['max_domains']) {
            throw new \DomainException(I18n::t(
                'The :plan plan allows at most :max active domains. Upgrade the plan to add more domains.',
                ['plan' => (string) $plan['name'], 'max' => (int) $plan['max_domains']]
            ));
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $name = $domain;
        }
        $name = mb_substr($name, 0, 120);

        $timezone = trim((string) ($data['timezone'] ?? 'Asia/Jakarta'));
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $timezone = 'Asia/Jakarta';
        }

        $uptimeUrl = trim((string) ($data['uptime_url'] ?? ''));
        if ($uptimeUrl === '') {
            $scheme = in_array($domain, ['localhost', '127.0.0.1'], true) || str_starts_with($domain, '127.0.0.1:') ? 'http' : 'https';
            $uptimeUrl = $scheme . '://' . $domain . '/';
        } elseif (!filter_var($uptimeUrl, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $uptimeUrl)) {
            throw new \InvalidArgumentException(I18n::t('The uptime monitor URL must start with http:// or https://.'));
        }

        $failThreshold = max(1, min(5, (int) ($data['uptime_fail_threshold'] ?? 3)));

        // Generate guaranteed unique 16-char site_key
        do {
            $siteKey = Security::generateSiteKey();
            $exists = Database::fetchOne('SELECT id FROM sites WHERE site_key = ?', [$siteKey]);
        } while ($exists !== null);

        $customCollector = null;
        if (!empty($data['custom_collector_domain'])) {
            if (empty($plan['custom_cname'])) {
                throw new \DomainException(I18n::t('The Custom CNAME/Proxy feature is available on the Premium plan only.'));
            }
            $customCollector = Security::normalizeDomain((string) $data['custom_collector_domain']);
            if (!Security::isValidDomain($customCollector)) {
                throw new \InvalidArgumentException(I18n::t('Invalid custom CNAME domain.'));
            }
        }

        $now = Database::nowUtc();
        Database::execute(
            'INSERT INTO sites
                (user_id, name, site_key, domain, timezone, is_active, is_locked, archive_reason, uptime_enabled, uptime_url, uptime_fail_threshold, custom_collector_domain, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, 0, NULL, 1, ?, ?, ?, ?, ?, ?)',
            [$ownerId, $name, $siteKey, $domain, $timezone, $uptimeUrl, $failThreshold, $customCollector, $actorUserId, $now, $now]
        );
        $siteId = Database::lastInsertId();

        AuditLogger::log($ownerId, 'site.created', [
            'site_id' => $siteId,
            'domain' => $domain,
            'site_key' => $siteKey,
        ]);

        $created = self::getOwnedSite($ownerId, $siteId);
        return $created ?? [];
    }

    /**
     * Update domain settings (name, timezone, uptime config, custom CNAME for Premium).
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function updateSite(int $ownerId, int $siteId, array $data): array
    {
        $site = self::getOwnedSite($ownerId, $siteId);
        if ($site === null) {
            throw new \InvalidArgumentException(I18n::t('Domain not found.'));
        }

        $billing = SubscriptionService::ensureUserBilling($ownerId);
        $plan = $billing['plan'];

        $name = isset($data['name']) ? mb_substr(trim((string) $data['name']), 0, 120) : (string) $site['name'];
        if ($name === '') {
            $name = (string) $site['domain'];
        }

        $timezone = isset($data['timezone']) ? trim((string) $data['timezone']) : (string) $site['timezone'];
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $timezone = (string) $site['timezone'];
        }

        $uptimeEnabled = array_key_exists('uptime_enabled', $data) ? (!empty($data['uptime_enabled']) ? 1 : 0) : ((int) $site['uptime_enabled']);
        $uptimeUrl = isset($data['uptime_url']) ? trim((string) $data['uptime_url']) : (string) ($site['uptime_url'] ?? '');
        if ($uptimeUrl !== '' && (!filter_var($uptimeUrl, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $uptimeUrl))) {
            throw new \InvalidArgumentException(I18n::t('The uptime URL must start with http:// or https://.'));
        }

        $failThreshold = isset($data['uptime_fail_threshold'])
            ? max(1, min(5, (int) $data['uptime_fail_threshold']))
            : (int) $site['uptime_fail_threshold'];

        $customCollector = $site['custom_collector_domain'];
        if (array_key_exists('custom_collector_domain', $data)) {
            $rawCustom = trim((string) $data['custom_collector_domain']);
            if ($rawCustom === '') {
                $customCollector = null;
            } else {
                if (empty($plan['custom_cname'])) {
                    throw new \DomainException('Custom CNAME/Proxy tersedia khusus paket Premium.');
                }
                $norm = Security::normalizeDomain($rawCustom);
                if (!Security::isValidDomain($norm)) {
                    throw new \InvalidArgumentException(I18n::t('Invalid custom CNAME domain.'));
                }
                $customCollector = $norm;
            }
        }

        Database::execute(
            'UPDATE sites
             SET name = ?, timezone = ?, uptime_enabled = ?, uptime_url = ?, uptime_fail_threshold = ?, custom_collector_domain = ?, updated_at = ?
             WHERE id = ? AND user_id = ?',
            [$name, $timezone, $uptimeEnabled, $uptimeUrl !== '' ? $uptimeUrl : null, $failThreshold, $customCollector, Database::nowUtc(), $siteId, $ownerId]
        );

        AuditLogger::log($ownerId, 'site.updated', [
            'site_id' => $siteId,
            'domain' => $site['domain'],
            'timezone' => $timezone,
        ]);

        return self::getOwnedSite($ownerId, $siteId) ?? [];
    }

    /**
     * Regenerate unique 16-char site_key (audited).
     * @return array<string, mixed>
     */
    public static function regenerateSiteKey(int $ownerId, int $siteId): array
    {
        $site = self::getOwnedSite($ownerId, $siteId);
        if ($site === null) {
            throw new \InvalidArgumentException(I18n::t('Domain not found.'));
        }
        do {
            $newKey = Security::generateSiteKey();
            $exists = Database::fetchOne('SELECT id FROM sites WHERE site_key = ?', [$newKey]);
        } while ($exists !== null);

        Database::execute('UPDATE sites SET site_key = ?, updated_at = ? WHERE id = ? AND user_id = ?', [$newKey, Database::nowUtc(), $siteId, $ownerId]);
        AuditLogger::log($ownerId, 'site.key_regenerated', ['site_id' => $siteId, 'domain' => $site['domain']]);
        return self::getOwnedSite($ownerId, $siteId) ?? [];
    }

    /**
     * Delete domain permanently (cascades raw_events, rollups, audits, uptime).
     */
    public static function deleteSite(int $ownerId, int $siteId): void
    {
        $site = self::getOwnedSite($ownerId, $siteId);
        if ($site === null) {
            throw new \InvalidArgumentException(I18n::t('Domain not found.'));
        }
        $domain = (string) $site['domain'];
        Database::execute('DELETE FROM sites WHERE id = ? AND user_id = ?', [$siteId, $ownerId]);
        AuditLogger::log($ownerId, 'site.deleted', ['site_id' => $siteId, 'domain' => $domain]);
    }

    /**
     * Generate embed tracking snippet (<script defer data-site-id="..." src="..."></script>).
     * Supports Premium Custom CNAME/Proxy domain.
     * @param array<string, mixed> $site
     * @return array{snippet: string, script_url: string, collector_url: string, site_key: string, custom_cname: bool}
     */
    public static function buildEmbedSnippet(array $site, string $appUrl, bool $allowCustomCname = false): array
    {
        $baseUrl = rtrim($appUrl, '/');
        $customDomain = $allowCustomCname ? (string) ($site['custom_collector_domain'] ?? '') : '';
        $siteKey = (string) $site['site_key'];

        if ($customDomain !== '') {
            $scriptUrl = 'https://' . $customDomain . '/t.js';
            $collectorUrl = 'https://' . $customDomain . '/api/collect.php';
            $snippet = sprintf(
                '<script defer data-site-id="%s" data-endpoint="%s" src="%s"></script>',
                Security::e($siteKey),
                Security::e($collectorUrl),
                Security::e($scriptUrl)
            );
        } else {
            $scriptUrl = $baseUrl . '/t.js';
            $collectorUrl = $baseUrl . '/api/collect.php';
            $snippet = sprintf(
                '<script defer data-site-id="%s" src="%s"></script>',
                Security::e($siteKey),
                Security::e($scriptUrl)
            );
        }

        return [
            'snippet' => $snippet,
            'script_url' => $scriptUrl,
            'collector_url' => $collectorUrl,
            'site_key' => $siteKey,
            'custom_cname' => $customDomain !== '',
        ];
    }

    /**
     * Enable / get read-only share link for a site (Starter: 1 link max, Premium: multi link, Free: 0).
     * @return array<string, mixed>
     */
    public static function createOrGetShareLink(int $ownerId, int $siteId): array
    {
        $site = self::getOwnedSite($ownerId, $siteId);
        if ($site === null) {
            throw new \InvalidArgumentException(I18n::t('Domain not found.'));
        }
        $billing = SubscriptionService::ensureUserBilling($ownerId);
        $plan = $billing['plan'];
        $maxShares = (int) ($plan['max_share_links'] ?? 0);
        if ($maxShares <= 0) {
            throw new \DomainException(I18n::t('Read-only share links are available on Starter (1 link) and Premium.'));
        }

        $existing = Database::fetchOne(
            'SELECT * FROM share_links WHERE site_id = ? AND user_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 1',
            [$siteId, $ownerId]
        );
        $watermark = !empty($plan['share_watermark']) ? 1 : 1; // Watermark for Starter/Premium per spec

        if ($existing !== null) {
            return self::formatShareLink($existing);
        }

        $activeTotal = (int) Database::fetchValue('SELECT COUNT(*) FROM share_links WHERE user_id = ? AND is_active = 1', [$ownerId]);
        if ($activeTotal >= $maxShares) {
            // On Starter (max 1), replace/deactivate oldest share link or inform cleanly
            if ($maxShares === 1) {
                Database::execute('UPDATE share_links SET is_active = 0 WHERE user_id = ?', [$ownerId]);
            } else {
                throw new \DomainException("Batas {$maxShares} share link aktif tercapai. Nonaktifkan link lama terlebih dahulu.");
            }
        }

        $token = bin2hex(random_bytes(20)); // 40 chars
        $now = Database::nowUtc();
        Database::execute(
            'INSERT INTO share_links (site_id, user_id, token, is_active, watermark_enabled, views_count, created_at)
             VALUES (?, ?, ?, 1, ?, 0, ?)',
            [$siteId, $ownerId, $token, $watermark, $now]
        );
        AuditLogger::log($ownerId, 'share_link.created', ['site_id' => $siteId, 'domain' => $site['domain']]);

        $created = Database::fetchOne('SELECT * FROM share_links WHERE token = ?', [$token]);
        return self::formatShareLink($created ?? []);
    }

    public static function revokeShareLink(int $ownerId, int $siteId): void
    {
        $site = self::getOwnedSite($ownerId, $siteId);
        if ($site === null) {
            throw new \InvalidArgumentException(I18n::t('Domain not found.'));
        }
        Database::execute('UPDATE share_links SET is_active = 0 WHERE site_id = ? AND user_id = ?', [$siteId, $ownerId]);
        AuditLogger::log($ownerId, 'share_link.revoked', ['site_id' => $siteId, 'domain' => $site['domain']]);
    }

    /**
     * Resolve public read-only share token and increment view counter.
     * @return array<string, mixed>|null
     */
    public static function getShareByToken(string $token): ?array
    {
        $token = trim($token);
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return null;
        }
        $share = Database::fetchOne('SELECT * FROM share_links WHERE token = ? AND is_active = 1', [$token]);
        if ($share === null) {
            return null;
        }
        $ownerId = (int) $share['user_id'];
        $billing = SubscriptionService::ensureUserBilling($ownerId);
        if ((int) ($billing['plan']['max_share_links'] ?? 0) <= 0) {
            return null;
        }
        $site = Database::fetchOne('SELECT * FROM sites WHERE id = ?', [(int) $share['site_id']]);
        if ($site === null) {
            return null;
        }
        Database::execute(
            'UPDATE share_links SET views_count = views_count + 1, last_viewed_at = ? WHERE id = ?',
            [Database::nowUtc(), (int) $share['id']]
        );
        $share['site'] = $site;
        $share['plan'] = $billing['plan'];
        $share['watermark_enabled'] = true;
        return $share;
    }

    public static function setSelfExclusion(int $userId, bool $exclude): void
    {
        Database::execute('UPDATE users SET self_excluded = ?, updated_at = ? WHERE id = ?', [$exclude ? 1 : 0, Database::nowUtc(), $userId]);
        AuditLogger::log($userId, 'privacy.self_exclusion_toggled', ['excluded' => $exclude]);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function formatShareLink(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'site_id' => (int) ($row['site_id'] ?? 0),
            'token' => (string) ($row['token'] ?? ''),
            'url' => rtrim((string) \From\Core\Config::get('app.url'), '/') . '/share/' . ($row['token'] ?? ''),
            'is_active' => (int) ($row['is_active'] ?? 0) === 1,
            'watermark_enabled' => (int) ($row['watermark_enabled'] ?? 1) === 1,
            'views_count' => (int) ($row['views_count'] ?? 0),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }
}
