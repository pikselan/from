<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Cache;
use From\Core\I18n;
use From\Core\Config;
use From\Core\Database;
use From\Core\Logger;
use From\Core\RateLimiter;
use From\Core\Response;
use From\Core\Security;

/**
 * Core event ingestion engine for From (POST /api/collect.php).
 * Enforces Hard Invariants #1, #4, #5, #6 and privacy-first data minimization.
 */
final class CollectorService
{
    /**
     * Handle CORS preflight (OPTIONS /api/collect.php).
     * Validates Origin/Referer strictly against the registered domain for site_key.
     */
    public static function handlePreflight(): void
    {
        Response::collectorSecurityHeaders();

        $siteKey = trim((string) ($_GET['k'] ?? $_SERVER['HTTP_X_FROM_SITE'] ?? ''));
        $site = null;
        if ($siteKey !== '' && preg_match('/^[a-z0-9]{16}$/', $siteKey)) {
            $site = Database::fetchOne(
                'SELECT id, domain, is_active, is_locked FROM sites WHERE site_key = ? LIMIT 1',
                [$siteKey]
            );
        }

        if ($site === null) {
            Response::error('INVALID_SITE_KEY', I18n::t('Invalid site key for CORS preflight validation.'), 403);
        }

        $validatedOrigin = Security::validateCollectorOrigin((string) $site['domain']);
        if ($validatedOrigin === null) {
            Security::applyStrictCors(null);
            Response::error('ORIGIN_NOT_ALLOWED', I18n::t('Origin does not match the registered domain.'), 403);
        }

        Security::applyStrictCors($validatedOrigin);
        http_response_code(204);
        exit;
    }

    /**
     * Process incoming tracking payload from t.js or custom API call.
     * @param array<string, mixed> $body
     */
    public static function collect(array $body): void
    {
        Response::collectorSecurityHeaders();

        // 1. Identify site_key
        $siteKey = trim((string) ($body['site_key'] ?? $body['k'] ?? $_GET['k'] ?? $_SERVER['HTTP_X_FROM_SITE'] ?? ''));
        if ($siteKey === '' || !preg_match('/^[a-z0-9]{16}$/', $siteKey)) {
            Security::applyStrictCors(null);
            Response::error('INVALID_SITE_KEY', I18n::t('The site_key parameter (16 characters) is required and must be valid.'), 400);
        }

        $site = Database::fetchOne('SELECT * FROM sites WHERE site_key = ? LIMIT 1', [$siteKey]);
        if ($site === null) {
            Security::applyStrictCors(null);
            Response::error('SITE_NOT_FOUND', I18n::t('No domain found for that site_key.'), 404);
        }

        $siteId = (int) $site['id'];
        $ownerId = (int) $site['user_id'];
        $registeredDomain = (string) $site['domain'];

        // 2. Invariant #4: Strict Origin / Referer verification & strict CORS (never wildcard *)
        $validatedOrigin = Security::validateCollectorOrigin($registeredDomain);
        if ($validatedOrigin === null) {
            Security::applyStrictCors(null);
            Response::error('ORIGIN_NOT_ALLOWED', I18n::t('Origin/Referer is not allowed for domain ') . $registeredDomain . '.', 403);
        }
        Security::applyStrictCors($validatedOrigin);

        // 3. Invariant #6: Reject collection if domain is locked/archived (e.g., after plan downgrade)
        if (empty($site['is_active']) || !empty($site['is_locked'])) {
            Response::error('SITE_LOCKED', I18n::t('This domain is archived or locked. Reactivate it in the dashboard.'), 403);
        }

        // 4. Self-exclusion & Global Privacy Control (GPC)
        if (self::isSelfExcluded($siteKey, $ownerId, $body)) {
            Response::json([
                'ok' => true,
                'ignored' => true,
                'reason' => 'self_excluded',
            ]);
        }

        // 4b. Core Web Vitals (RUM) — event ringan, tidak memakai kuota pageview
        if ((string) ($body['t'] ?? $body['event_type'] ?? '') === 'vitals' || isset($body['metric'], $body['value'])) {
            $device = (string) (GeoService::parseUserAgent($userAgent ?? (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))['device'] ?? 'desktop');
            $recorded = VitalsService::record(
                $siteId,
                (string) ($body['metric'] ?? ''),
                (float) ($body['value'] ?? 0),
                Security::normalizeUrl((string) ($body['p'] ?? $body['path'] ?? '/'))['clean_path'],
                mb_substr($device, 0, 16)
            );
            Response::json(['ok' => true, 'recorded' => $recorded]);
        }

        // 5. Bot / Headless / Crawler filtering
        // Bot tidak pernah masuk ke raw_events (agar metrik pengunjung bersih), tetapi bila
        // opsi analytics.record_bots aktif, kunjungannya dicatat ringkas di tabel bot_hits
        // supaya muncul pada laporan "Robots/Spiders".
        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $webdriver = !empty($body['wd']) || !empty($body['webdriver']);
        if (GeoService::isBot($userAgent, $webdriver)) {
            if (SettingsService::recordBots()) {
                try {
                    $botPath = Security::normalizeUrl((string) ($body['p'] ?? $body['path'] ?? '/'))['clean_path'];
                    Database::execute(
                        'INSERT INTO bot_hits (site_id, bot_name, path, country_code, user_agent_family, created_at)
                         VALUES (?, ?, ?, ?, ?, ?)',
                        [
                            $siteId,
                            mb_substr(GeoService::botName($userAgent, $webdriver), 0, 64),
                            mb_substr((string) $botPath, 0, 191),
                            (string) (GeoService::resolve(Security::clientIp(), $_SERVER)['country_code'] ?? 'XX'),
                            mb_substr((string) (GeoService::parseUserAgent($userAgent)['browser'] ?? 'Other'), 0, 64),
                            Database::nowUtc(),
                        ]
                    );
                } catch (\Throwable) {
                    // Pengamatan bot bersifat best-effort: jangan gagalkan collector.
                }
            }
            Response::json([
                'ok' => true,
                'ignored' => true,
                'reason' => 'bot',
            ]);
        }

        // 6. Rate limiting (DB-backed, transient IP bucket)
        $clientIp = Security::clientIp();
        $rlMax = (int) Config::get('security.collector_rate_limit_per_min', 120);
        $ipBucket = substr(hash('sha256', $clientIp . '|' . $siteKey . '|' . gmdate('Y-m-d')), 0, 24);
        $rate = RateLimiter::attempt('collect', $siteId . ':' . $ipBucket, $rlMax, 60);
        if (!$rate['allowed']) {
            header('Retry-After: ' . (string) max(1, $rate['retry_after']));
            Response::error('RATE_LIMITED', 'Terlalu banyak permintaan dari klien ini. Coba lagi beberapa detik lagi.', 429);
        }

        // 7. Invariant #5: Anti-Boncos & Grace Period Quota Check
        $quota = SubscriptionService::checkCollectorQuota($ownerId);
        header('X-From-Quota-Status: ' . $quota['status']);
        if (!$quota['allowed']) {
            header('Retry-After: 3600');
            Response::error(
                'QUOTA_EXCEEDED',
                I18n::t('The monthly pageview quota and grace period are exhausted. Ingestion is paused until the plan is upgraded.'),
                429,
                [
                    'quota_status' => $quota['status'],
                    'used' => $quota['used'],
                    'quota_limit' => $quota['quota_limit'],
                    'grace_ends_at' => $quota['grace_ends_at'],
                ]
            );
        }

        // 8. Validate event type & plan gating
        $eventType = strtolower(trim((string) ($body['t'] ?? $body['type'] ?? 'pageview')));
        if (!in_array($eventType, ['pageview', 'heartbeat', 'custom', '404'], true)) {
            Response::error('INVALID_EVENT_TYPE', I18n::t('The event type must be pageview, heartbeat, custom, or 404.'), 400);
        }

        $billing = SubscriptionService::ensureUserBilling($ownerId);
        $plan = $billing['plan'];
        $eventName = null;

        if ($eventType === 'custom') {
            if (empty($plan['custom_events'])) {
                Response::error('FEATURE_NOT_AVAILABLE', I18n::t('Custom events are available on the Premium plan only.'), 403);
            }
            $rawName = trim((string) ($body['n'] ?? $body['name'] ?? $body['event_name'] ?? ''));
            if ($rawName === '' || !preg_match('/^[a-zA-Z0-9_.:\- ]{1,64}$/', $rawName)) {
                Response::error('INVALID_EVENT_NAME', I18n::t('The custom event name must be 1–64 alphanumeric characters.'), 400);
            }
            $eventName = $rawName;
        }

        // 9. Normalize URL path & UTM parameters
        $rawPath = (string) ($body['p'] ?? $body['path'] ?? '/');
        $norm = Security::normalizeUrl($rawPath);
        if (!empty($body['is_404']) || (isset($body['status_code']) && (int) $body['status_code'] === 404)) {
            $eventType = '404';
        }

        // 10. Normalize referrer
        $rawReferrer = array_key_exists('r', $body) ? (string) $body['r'] : (string) ($body['referrer'] ?? '');
        $referrerDomain = Security::normalizeReferrer($rawReferrer, $registeredDomain);
        $search = Security::parseSearchReferrer($rawReferrer);

        // 11. Invariant #1: Privacy Daily Rotating Visitor Hash (raw IP NEVER stored!)
        $todayUtc = gmdate('Y-m-d');
        $visitorHash = Security::dailyVisitorHash($clientIp, $userAgent, $siteId, $todayUtc);

        // Sanitize session ID (client ephemeral storage or derived daily anonymous session)
        $rawSid = trim((string) ($body['sid'] ?? $body['session_id'] ?? ''));
        $sessionId = preg_replace('/[^a-zA-Z0-9_\-]/', '', substr($rawSid, 0, 64)) ?? '';
        if ($sessionId === '' || strlen($sessionId) < 6) {
            $sessionId = substr(hash('sha256', $visitorHash . '|' . $todayUtc), 0, 32);
        }

        // 12. Active heartbeat duration (visible-only, capped strictly 1..30s)
        $durationSec = 0;
        if ($eventType === 'heartbeat') {
            $rawDur = (int) ($body['d'] ?? $body['duration'] ?? 15);
            $durationSec = min(30, max(1, $rawDur));
        }

        // 13. Enrich with GeoIP (MaxMind .mmdb + CDN headers) & UA parsing
        $geo = GeoService::resolve($clientIp, $_SERVER);
        $uaInfo = GeoService::parseUserAgent($userAgent);

        // Optional explicit UTM body overrides
        $utmSource = self::cleanUtm($norm['utm_source'] ?? ($body['utm_source'] ?? null));
        $utmMedium = self::cleanUtm($norm['utm_medium'] ?? ($body['utm_medium'] ?? null));
        $utmCampaign = self::cleanUtm($norm['utm_campaign'] ?? ($body['utm_campaign'] ?? null));

        $now = Database::nowUtc();

        // 14. Insert raw_events row (ZERO raw IP stored!)
        Database::execute(
            'INSERT INTO raw_events
                (site_id, visitor_hash, session_id, event_type, event_name, path, referrer_domain, country_code, city, device_type, browser, os, search_engine, search_query, utm_source, utm_medium, utm_campaign, duration_sec, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $siteId,
                $visitorHash,
                $sessionId,
                $eventType,
                $eventName,
                $norm['clean_path'],
                $referrerDomain,
                $geo['country_code'],
                $geo['city'],
                $uaInfo['device_type'],
                $uaInfo['browser'],
                $uaInfo['os'],
                $search['engine'],
                $search['query'],
                $utmSource,
                $utmMedium,
                $utmCampaign,
                $durationSec,
                $now,
            ]
        );

        // 15. Record monthly usage (pageview & custom count toward monthly quota)
        if ($eventType === 'pageview' || $eventType === 'custom') {
            SubscriptionService::recordUsage($ownerId, $siteId, $eventType === 'pageview');
        }

        // 16. Bust real-time cache for immediate dashboard updates
        Cache::delete('realtime', 'site:' . $siteId);

        $statusCode = ($quota['status'] === 'grace' || $quota['status'] === 'warning_80') ? $quota['status'] : 'ok';
        Response::json([
            'ok' => true,
            'status' => $statusCode,
            'grace' => $quota['in_grace'],
        ], 202);
    }

    /**
     * Determine if request should be excluded due to self-exclusion, GPC, or owner exclusion.
     * @param array<string, mixed> $body
     */
    private static function isSelfExcluded(string $siteKey, int $ownerId, array $body): bool
    {
        // Explicit header from app.js / t.js
        if (isset($_SERVER['HTTP_X_FROM_EXCLUDE']) && (string) $_SERVER['HTTP_X_FROM_EXCLUDE'] === '1') {
            return true;
        }
        // Cookie from_ignore=1
        if (isset($_COOKIE['from_ignore']) && (string) $_COOKIE['from_ignore'] === '1') {
            return true;
        }
        // Payload flag
        if (!empty($body['self_excluded'])) {
            return true;
        }
        // Global Privacy Control (Sec-GPC: 1)
        if (isset($_SERVER['HTTP_SEC_GPC']) && (string) $_SERVER['HTTP_SEC_GPC'] === '1') {
            return true;
        }
        // If current browser session is logged in as site owner (or owner team member) AND owner enabled self_excluded=1
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])) {
            $loggedUid = (int) $_SESSION['user_id'];
            if ($loggedUid === $ownerId) {
                $ownerRow = Database::fetchOne('SELECT self_excluded FROM users WHERE id = ?', [$ownerId]);
                if ($ownerRow !== null && (int) $ownerRow['self_excluded'] === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function cleanUtm(mixed $val): ?string
    {
        if (!is_scalar($val)) {
            return null;
        }
        $s = trim((string) $val);
        if ($s === '') {
            return null;
        }
        return mb_substr($s, 0, 100);
    }
}
