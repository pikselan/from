<?php

declare(strict_types=1);

namespace From\Core;

/**
 * Security helpers: CSRF, strict Origin & CORS, privacy-preserving Daily IP Hash,
 * URL normalization, domain validation, and anonymized audit IP masking.
 */
final class Security
{
    /**
     * Generate or retrieve CSRF token for current session.
     */
    public static function csrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        if (empty($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf_token'];
    }

    /**
     * Hidden HTML input for forms.
     */
    public static function csrfField(): string
    {
        $token = htmlspecialchars(self::csrfToken(), ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="_csrf" value="' . $token . '">';
    }

    /**
     * Verify CSRF token from header X-CSRF-Token or body _csrf (timing-safe).
     */
    public static function verifyCsrf(?string $bodyToken = null): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        $sessionToken = $_SESSION['_csrf_token'] ?? '';
        if (!is_string($sessionToken) || strlen($sessionToken) < 32) {
            return false;
        }

        $headerName = (string) Config::get('security.csrf_header', 'X-CSRF-Token');
        $headerKey = 'HTTP_' . strtoupper(str_replace('-', '_', $headerName));
        $candidate = $_SERVER[$headerKey] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $bodyToken ?? ($_POST['_csrf'] ?? '');
        if (!is_string($candidate) || $candidate === '') {
            return false;
        }
        return hash_equals($sessionToken, $candidate);
    }

    /**
     * Require valid CSRF token for mutating requests; sends 403 JSON on failure.
     */
    public static function requireCsrf(?string $bodyToken = null): void
    {
        if (!self::verifyCsrf($bodyToken)) {
            Response::error('CSRF_TOKEN_INVALID', 'Token CSRF tidak valid atau kedaluwarsa. Muat ulang halaman lalu coba lagi.', 403);
        }
    }

    /**
     * Escape output safely for HTML rendering.
     */
    public static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Invariant #1: Daily rotating privacy hash.
     * Exact formula: SHA256(IP + UserAgent + site_id + YYYY-MM-DD + server_salt)
     * Raw IP is NEVER stored in analytics tables.
     */
    public static function dailyVisitorHash(string $ip, string $userAgent, int $siteId, ?string $utcDate = null): string
    {
        $date = $utcDate ?? gmdate('Y-m-d');
        $salt = (string) Config::get('app.privacy_hash_salt', '');
        return hash('sha256', $ip . $userAgent . (string) $siteId . $date . $salt);
    }

    /**
     * Extract client IP (used transiently in memory for hash & rate limiting only).
     */
    public static function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
            $first = trim($parts[0] ?? '');
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                return $first;
            }
        }
        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
    }

    /**
     * Mask IP address for security audit log (privacy-first: no full raw IP stored permanently).
     */
    public static function maskIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $ip);
            return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.x';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $segments = explode(':', $ip);
            return implode(':', array_slice($segments, 0, 3)) . '::x';
        }
        return 'masked';
    }

    /**
     * Sanitize and normalize domain string (strip scheme, path, port if standard, lowercase).
     */
    public static function normalizeDomain(string $input): string
    {
        $val = strtolower(trim($input));
        $val = preg_replace('#^https?://#i', '', $val) ?? $val;
        $val = explode('/', $val, 2)[0];
        $val = explode('?', $val, 2)[0];
        $val = explode('#', $val, 2)[0];
        // Remove standard ports
        $val = preg_replace('/:(80|443)$/', '', $val) ?? $val;
        // Strip leading www.
        $val = preg_replace('/^www\./i', '', $val) ?? $val;
        $val = rtrim($val, '.');
        return preg_replace('/[^a-z0-9.\-:\[\]]/', '', $val) ?? '';
    }

    /**
     * Validate hostname/domain format.
     */
    public static function isValidDomain(string $domain): bool
    {
        $norm = self::normalizeDomain($domain);
        if ($norm === '' || strlen($norm) > 191) {
            return false;
        }
        // Allow localhost or IP in dev/preview, or valid FQDN
        if ($norm === 'localhost' || filter_var($norm, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return (bool) preg_match('/^(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $norm);
    }

    /**
     * Invariant #4: Strict Origin & Referer verification against registered site domain.
     * Returns validated origin header string if allowed, or null if rejected/missing.
     */
    public static function validateCollectorOrigin(string $registeredDomain): ?string
    {
        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        $referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));

        $candidateUrl = $origin !== '' ? $origin : $referer;
        if ($candidateUrl === '' || strtolower($candidateUrl) === 'null') {
            return null;
        }

        $parts = parse_url($candidateUrl);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $candidateHost = strtolower((string) $parts['host']);
        $candidateHostNoPort = preg_replace('/:\d+$/', '', $candidateHost) ?? $candidateHost;
        $candidateClean = preg_replace('/^www\./i', '', $candidateHostNoPort) ?? $candidateHostNoPort;

        $registered = self::normalizeDomain($registeredDomain);
        $registeredClean = preg_replace('/^www\./i', '', $registered) ?? $registered;

        $matched = ($candidateClean === $registeredClean);

        // Also allow host WITH non-standard port if registered domain explicitly includes that port (e.g., 127.0.0.1:8080)
        if (!$matched) {
            $hostWithPort = $candidateHost;
            if (isset($parts['port'])) {
                $hostWithPort = $candidateHostNoPort . ':' . (int) $parts['port'];
            }
            if ($hostWithPort === $registered || $candidateHostNoPort === $registered) {
                $matched = true;
            }
        }

        if (!$matched) {
            return null;
        }

        // Build strict Origin header to echo in CORS
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $portPart = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        return $scheme . '://' . $candidateHostNoPort . $portPart;
    }

    /**
     * Apply strict CORS headers ONLY for validated origin (never wildcard *).
     */
    public static function applyStrictCors(?string $validatedOrigin): void
    {
        header('Vary: Origin');
        if ($validatedOrigin !== null && $validatedOrigin !== '') {
            header('Access-Control-Allow-Origin: ' . $validatedOrigin);
            header('Access-Control-Allow-Methods: POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, X-From-Exclude, X-From-Site');
            header('Access-Control-Max-Age: 600');
        }
    }

    /**
     * Normalize URL path & query per Section 1A:
     - strip hash
     - collapse duplicate slashes
     - trim trailing slash (except root '/')
     - lowercase path safely
     - strip all query params EXCEPT utm_source, utm_medium, utm_campaign, utm_term, utm_content
     * @return array{path: string, clean_path: string, utm_source: ?string, utm_medium: ?string, utm_campaign: ?string}
     */
    public static function normalizeUrl(string $rawPath): array
    {
        $trimmed = trim($rawPath);
        if ($trimmed === '') {
            return [
                'path' => '/',
                'clean_path' => '/',
                'utm_source' => null,
                'utm_medium' => null,
                'utm_campaign' => null,
            ];
        }

        // Strip fragment
        $withoutHash = explode('#', $trimmed, 2)[0];

        $pathPart = $withoutHash;
        $queryPart = '';
        if (str_contains($withoutHash, '?')) {
            [$pathPart, $queryPart] = explode('?', $withoutHash, 2);
        }

        // If full URL was accidentally passed, extract path & query
        if (preg_match('#^https?://#i', $pathPart)) {
            $parsed = parse_url($withoutHash);
            $pathPart = (string) ($parsed['path'] ?? '/');
            $queryPart = (string) ($parsed['query'] ?? '');
        }

        $path = '/' . ltrim($pathPart, '/');
        $path = preg_replace('#/+#', '/', $path) ?? $path;
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        // Safe lowercase path for canonical analytics aggregation
        $lowerPath = function_exists('mb_strtolower') ? mb_strtolower($path, 'UTF-8') : strtolower($path);
        $lowerPath = mb_substr($lowerPath, 0, 240);

        // Extract only utm_* parameters
        $utmSource = null;
        $utmMedium = null;
        $utmCampaign = null;
        $keptParams = [];

        if ($queryPart !== '') {
            parse_str($queryPart, $params);
            $allowedUtm = ['utm_source', 'utm_medium', 'utm_campaign'];
            foreach ($allowedUtm as $k) {
                if (isset($params[$k]) && is_scalar($params[$k])) {
                    $cleanVal = mb_substr(trim((string) $params[$k]), 0, 100);
                    if ($cleanVal !== '') {
                        $keptParams[$k] = $cleanVal;
                        if ($k === 'utm_source') {
                            $utmSource = $cleanVal;
                        } elseif ($k === 'utm_medium') {
                            $utmMedium = $cleanVal;
                        } elseif ($k === 'utm_campaign') {
                            $utmCampaign = $cleanVal;
                        }
                    }
                }
            }
        }

        // Keep analytics dimension `clean_path` free of noise query params; optionally preserve utm attribution separately
        return [
            'path' => $lowerPath,
            'clean_path' => $lowerPath,
            'utm_source' => $utmSource,
            'utm_medium' => $utmMedium,
            'utm_campaign' => $utmCampaign,
        ];
    }

    /**
     * Deteksi mesin pencari & ekstrak kata kunci dari URL referrer (laporan
     * "Search Keyphrases" / "Search Keywords"). URL penuh tidak disimpan.
     * @return array{engine: ?string, query: ?string}
     */
    public static function parseSearchReferrer(string $referrerUrl): array
    {
        if ($referrerUrl === '' || !str_contains($referrerUrl, '?')) {
            return ['engine' => null, 'query' => null];
        }
        $parts = parse_url($referrerUrl);
        if (!is_array($parts) || empty($parts['host'])) {
            return ['engine' => null, 'query' => null];
        }
        $host = strtolower((string) $parts['host']);
        $engines = [
            'google' => '/^(www\.)?google\./',
            'bing' => '/^(www\.)?bing\.com$/',
            'yahoo' => '/^(search\.)?yahoo\./',
            'yandex' => '/^(www\.)?yandex\./',
            'duckduckgo' => '/^(html\.)?duckduckgo\.com$/',
            'baidu' => '/^(www\.)?baidu\.com$/',
            'ecosia' => '/^(www\.)?ecosia\.org$/',
            'brave' => '/^search\.brave\.com$/',
            'startpage' => '/^(www\.)?startpage\.com$/',
            'naver' => '/^(search\.)?naver\.com$/',
            'seznam' => '/^(search\.)?seznam\.cz$/',
            'qwant' => '/^(www\.)?qwant\.com$/',
            'ask' => '/^(www\.)?ask\.com$/',
        ];
        $engine = null;
        foreach ($engines as $name => $pattern) {
            if (preg_match($pattern, $host) === 1) {
                $engine = $name;
                break;
            }
        }
        if ($engine === null) {
            return ['engine' => null, 'query' => null];
        }
        parse_str((string) ($parts['query'] ?? ''), $query);
        $keys = $engine === 'yandex' ? ['text', 'q'] : ['q', 'p', 'query', 'wd', 'text', 'k'];
        foreach ($keys as $key) {
            if (isset($query[$key]) && is_string($query[$key])) {
                $value = trim((string) preg_replace('/\s+/u', ' ', $query[$key]));
                if ($value !== '') {
                    return ['engine' => $engine, 'query' => mb_substr($value, 0, 191)];
                }
            }
        }
        return ['engine' => $engine, 'query' => null];
    }

    /**
     * Normalize referrer URL into clean domain name (or 'Direct').
     */
    public static function normalizeReferrer(?string $referrer, string $siteDomain): string
    {
        $ref = trim((string) $referrer);
        if ($ref === '') {
            return 'Direct';
        }
        $host = parse_url($ref, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return 'Direct';
        }
        $clean = strtolower(preg_replace('/^www\./i', '', $host) ?? $host);
        $siteClean = self::normalizeDomain($siteDomain);
        if ($clean === $siteClean || str_ends_with($clean, '.' . $siteClean)) {
            return 'Direct';
        }
        return mb_substr($clean, 0, 180);
    }

    /**
     * Generate unique 16-char site_key (lowercase alphanumeric, cryptographically secure).
     */
    public static function generateSiteKey(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $max = strlen($alphabet) - 1;
        $key = '';
        for ($i = 0; $i < 16; $i++) {
            $key .= $alphabet[random_int(0, $max)];
        }
        return $key;
    }
}
