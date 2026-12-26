<?php
declare(strict_types=1);

namespace From;

/** Logika collector: origin/CORS, bot filter, normalisasi, hash harian, kuota. */
final class Collector
{
    private const BOT_PATTERN = '/bot|crawl|spider|slurp|headless|phantom|curl|wget|lighthouse|facebookexternalhit|preview|monitoring|python-requests|go-http-client/i';
    private const MAX_BATCH = 25;

    public static function handle(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        $referer = $_SERVER['HTTP_REFERER'] ?? null;

        if ($method === 'OPTIONS') {
            $key = (string) ($_GET['site'] ?? ($_GET['k'] ?? ''));
            $site = $key !== '' ? Sites::byKey($key) : null;
            if ($site) {
                $allowed = Security::verifyOrigin($origin, $referer, (string) $site['domain']);
            } else {
                // Preflight tanpa site_key: hanya izinkan origin yang terdaftar aktif
                $allowed = null;
                if ($origin && ($host = parse_url($origin, PHP_URL_HOST))) {
                    $norm = Security::normalizeDomain((string) $host);
                    if ($norm && Database::scalar('SELECT 1 FROM sites WHERE is_active = 1 AND domain IN (?, ?) LIMIT 1', [$norm, 'www.' . $norm])) {
                        $allowed = $origin;
                    }
                }
            }
            Security::applyCollectorCors($allowed);
            http_response_code($allowed ? 204 : 403);
            exit;
        }
        if ($method !== 'POST') {
            api_error(405, 'Method tidak diizinkan.');
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) {
            api_error(413, 'Payload terlalu besar.');
        }

        $body = api_input();
        $siteKey = (string) ($body['k'] ?? '');
        $site = Sites::byKey($siteKey);
        if (!$site) {
            api_error(403, 'site_key tidak valid atau domain tidak aktif.');
        }

        $allowedOrigin = Security::verifyOrigin($origin, $referer, (string) $site['domain']);
        Security::applyCollectorCors($allowedOrigin);
        if ($allowedOrigin === null) {
            api_error(403, 'Origin/Referer tidak cocok dengan domain terdaftar.');
        }

        $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512);
        if ($ua === '' || preg_match(self::BOT_PATTERN, $ua)) {
            api_ok(['ok' => true, 'recorded' => 0, 'ignored' => 'bot']);
        }
        $ip = Security::clientIp();
        $visitorHash = Security::visitorHash($ip, $ua, (string) $site['id']);

        // Self-exclusion: token di localStorage pemilik, divalidasi terhadap DB
        $se = (string) ($body['se'] ?? '');
        if ($se !== '' && !empty($site['self_exclude_token']) && hash_equals((string) $site['self_exclude_token'], $se)) {
            api_ok(['ok' => true, 'recorded' => 0, 'ignored' => 'self_excluded']);
        }
        // Flag global pemilik (bila dipakai lewat cookie pada origin yang sama)
        if (!empty($site['user_id'])) {
            $ownerExcl = Database::scalar('SELECT self_exclude FROM users WHERE id = ?', [$site['user_id']]);
            if ($ownerExcl && !empty($_COOKIE['from_owner_optout']) && hash_equals((string) $site['site_key'], (string) $_COOKIE['from_owner_optout'])) {
                api_ok(['ok' => true, 'recorded' => 0, 'ignored' => 'self_excluded']);
            }
        }

        if (!Security::rateLimit('collect:v:' . substr($visitorHash, 0, 32), 80, 60)) {
            api_error(429, 'Terlalu banyak permintaan dari pengunjung ini.');
        }
        if (!Security::rateLimit('collect:s:' . $siteKey, 3000, 60)) {
            api_error(429, 'Batas permintaan situs tercapai.');
        }

        $rawEvents = is_array($body['b'] ?? null) ? array_slice($body['b'], 0, self::MAX_BATCH) : [];
        if (!$rawEvents) {
            api_ok(['ok' => true, 'recorded' => 0]);
        }
        $pvCount = 0;
        $customCount = 0;
        foreach ($rawEvents as $ev) {
            if (!is_array($ev)) continue;
            $t = (string) ($ev['t'] ?? '');
            if ($t === 'pageview') $pvCount++;
            elseif ($t === 'custom') $customCount++;
        }
        if ($pvCount === 0 && $customCount === 0) {
            api_ok(['ok' => true, 'recorded' => 0]);
        }

        $user = Database::one('SELECT id, plan_code FROM users WHERE id = ?', [$site['user_id']]);
        if (!$user) {
            api_error(403, 'Akun pemilik tidak ditemukan.');
        }
        $usage = Usage::consume((int) $user['id'], (string) $user['plan_code'], $pvCount, $customCount);
        if (!$usage['allowed']) {
            api_error(429, 'Kuota pageview bulanan habis dan grace period berakhir. Pencatatan dijeda.');
        }
        // Custom events hanya untuk Premium
        $allowCustom = Plans::allows((string) $user['plan_code'], 'custom_events');

        $sessionRaw = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($body['i'] ?? ''));
        $sessionId = $sessionRaw !== '' ? substr($sessionRaw, 0, 40) : substr($visitorHash, 0, 32);
        $parsedUa = UserAgent::parse($ua);
        $geo = null;
        $rows = [];
        $now = Database::now();

        foreach ($rawEvents as $ev) {
            if (!is_array($ev)) continue;
            $type = (string) ($ev['t'] ?? '');
            if (!in_array($type, ['pageview', 'heartbeat', 'pageleave', 'custom'], true)) continue;
            if ($type === 'custom' && !$allowCustom) continue;

            $p = self::normalizePath((string) ($ev['p'] ?? '/'));
            $utm = self::extractUtm($p);
            $refDomain = self::referrerDomain((string) ($ev['r'] ?? ''), (string) $site['domain']);
            if ($geo === null) {
                $geo = Geo::lookup($ip);
            }
            $status = isset($ev['s']) ? (int) $ev['s'] : null;
            if ($status !== null && ($status < 100 || $status > 599)) $status = null;

            $rows[] = [
                'site_id'         => (int) $site['id'],
                'visitor_hash'    => $visitorHash, // SHA256(IP+UA+site_id+YYYY-MM-DD+salt)
                'session_id'      => $sessionId,
                'event_type'      => $type,
                'event_name'      => $type === 'custom' ? substr(preg_replace('/[^A-Za-z0-9 _.-]/', '', (string) ($ev['n'] ?? '')), 0, 100) : null,
                'path'            => $p,
                'referrer_domain' => $refDomain,
                'country_code'    => $geo['country_code'],
                'city'            => Plans::allows((string) $user['plan_code'], 'city') ? $geo['city'] : null,
                'device_type'     => $parsedUa['device_type'],
                'browser'         => $parsedUa['browser'],
                'os'              => $parsedUa['os'],
                'utm_source'      => $utm['utm_source'],
                'utm_medium'      => $utm['utm_medium'],
                'utm_campaign'    => $utm['utm_campaign'],
                'http_status'     => $status,
                'duration_sec'    => max(0, min(86400, (int) ($ev['d'] ?? 0))),
                'created_at'      => $now,
            ];
        }
        if (!$rows) {
            api_ok(['ok' => true, 'recorded' => 0]);
        }

        // Satu multi-row INSERT untuk seluruh batch (hemat query & inode)
        $cols = array_keys($rows[0]);
        $placeholders = [];
        $params = [];
        foreach ($rows as $r) {
            $placeholders[] = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
            foreach ($cols as $c) {
                $params[] = $r[$c];
            }
        }
        $sql = 'INSERT INTO raw_events (`' . implode('`,`', $cols) . '`) VALUES ' . implode(',', $placeholders);
        Database::q($sql, $params);

        // Durasi aktif sesi di-update ke event pageview agar rollup akurat
        foreach ($rows as $r) {
            if ($r['event_type'] === 'pageleave' && $r['duration_sec'] > 0) {
                Database::q(
                    'UPDATE raw_events SET duration_sec = GREATEST(duration_sec, ?)
                     WHERE site_id = ? AND session_id = ? AND created_at >= ?',
                    [$r['duration_sec'], $r['site_id'], $r['session_id'], gmdate('Y-m-d H:i:s', time() - 7200)]
                );
            }
        }
        api_ok(['ok' => true, 'recorded' => count($rows), 'grace_until' => $usage['grace_until'] ?? null]);
    }

    public static function normalizePath(string $raw): string
    {
        $p = parse_url($raw);
        $path = isset($p['path']) && $p['path'] !== '' ? $p['path'] : '/';
        if ($path[0] !== '/') $path = '/' . $path;
        $path = preg_replace('#/+#', '/', $path);
        // Lowercase hanya bila aman (tidak ada escape persen huruf besar)
        if (!preg_match('/%[0-9A-F]/', $path)) {
            $path = strtolower($path);
        }
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }
        $q = isset($p['query']) ? $p['query'] : '';
        parse_str($q, $params);
        $utm = [];
        foreach ($params as $k => $v) {
            if (preg_match('/^utm_[a-z0-9_]+$/i', (string) $k) && is_scalar($v)) {
                $utm[strtolower((string) $k)] = substr((string) $v, 0, 120);
            }
        }
        ksort($utm);
        $qs = http_build_query($utm, '', '&', PHP_QUERY_RFC3986);
        $out = $path . ($qs !== '' ? '?' . $qs : '');
        return substr($out, 0, 500);
    }

    private static function extractUtm(string $normalized): array
    {
        $q = parse_url($normalized, PHP_URL_QUERY);
        parse_str((string) $q, $p);
        return [
            'utm_source'   => isset($p['utm_source']) ? substr((string) $p['utm_source'], 0, 100) : null,
            'utm_medium'   => isset($p['utm_medium']) ? substr((string) $p['utm_medium'], 0, 100) : null,
            'utm_campaign' => isset($p['utm_campaign']) ? substr((string) $p['utm_campaign'], 0, 120) : null,
        ];
    }

    private static function referrerDomain(string $referrer, string $siteDomain): ?string
    {
        if ($referrer === '') return null;
        $h = parse_url($referrer, PHP_URL_HOST);
        if (!is_string($h) || $h === '') return null;
        $h = Security::normalizeDomain($h);
        if ($h === null || $h === $siteDomain || $h === 'www.' . $siteDomain || 'www.' . $h === $siteDomain) {
            return null;
        }
        return substr($h, 0, 191);
    }
}
