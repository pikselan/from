<?php
declare(strict_types=1);

namespace From;

use RuntimeException;

final class SecurityException extends RuntimeException {}

final class Security
{
    /* ---------------------------------------------------------------
     * IP & hash privasi
     * ------------------------------------------------------------- */

    /** IP klien: REMOTE_ADDR saja secara default (tidak percaya header spoofable). */
    public static function clientIp(): string
    {
        $cfg = from_config();
        if (!empty($cfg['trust_cdn_ip'])) {
            foreach (['CF-Connecting-IP', 'X-Real-IP'] as $h) {
                if (!empty($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $h))])) {
                    $candidate = trim((string) $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $h))]);
                    if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                        return $candidate;
                    }
                }
            }
        }
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    /** Invariant 1: daily rotating hash, tanpa IP mentah di analitik. */
    public static function visitorHash(string $ip, string $userAgent, $siteKeyOrId): string
    {
        return hash('sha256', implode('|', [
            $ip,
            $userAgent,
            (string) $siteKeyOrId,
            gmdate('Y-m-d'),
            from_config()['salt'],
        ]));
    }

    /** Untuk audit_logs.ip_address: hash harian tanpa UA/site. */
    public static function auditIpHash(string $ip): string
    {
        return hash('sha256', $ip . '|' . gmdate('Y-m-d') . '|' . from_config()['salt']);
    }

    public static function randomToken(int $bytes = 24): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function siteKey(): string
    {
        // 16 karakter alfanumerik unambiguous-ish, unik
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }

    /* ---------------------------------------------------------------
     * CSRF & Session
     * ------------------------------------------------------------- */

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = self::randomToken(32);
        }
        return (string) $_SESSION['csrf_token'];
    }

    public static function csrfCheck(?string $token): bool
    {
        return is_string($token)
            && !empty($_SESSION['csrf_token'])
            && hash_equals((string) $_SESSION['csrf_token'], $token);
    }

    public static function csrfRequireForm(): void
    {
        $token = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!self::csrfCheck(is_string($token) ? $token : null)) {
            http_response_code(403);
            exit('Token CSRF tidak valid. Muat ulang halaman dan coba lagi.');
        }
    }

    /* ---------------------------------------------------------------
     * Enkripsi rahasia (AES-256-GCM)
     * ------------------------------------------------------------- */

    public static function encrypt(?string $plain): ?string
    {
        if ($plain === null || $plain === '') {
            return null;
        }
        $key = hash('sha256', from_config()['encryption_key'], true);
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            throw new SecurityException('Enkripsi gagal.');
        }
        return base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(?string $payload): ?string
    {
        if ($payload === null || $payload === '') {
            return null;
        }
        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) < 28) {
            return null;
        }
        $key = hash('sha256', from_config()['encryption_key'], true);
        $iv  = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ct  = substr($raw, 28);
        $out = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $out === false ? null : $out;
    }

    /* ---------------------------------------------------------------
     * Validasi Origin & CORS (Invariant 4)
     * ------------------------------------------------------------- */

    public static function normalizeDomain(string $domain): ?string
    {
        $domain = strtolower(trim($domain));
        $domain = preg_replace('#^https?://#i', '', $domain);
        $domain = rtrim(explode('/', $domain)[0], '.');
        $domain = preg_replace('/:\d+$/', '', $domain);
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii !== false) {
                $domain = strtolower($ascii);
            }
        }
        if (strlen($domain) > 191 || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $domain)) {
            return null;
        }
        return $domain;
    }

    /** @return string|null Origin yang valid (untuk header ACAO), null jika ditolak */
    public static function verifyOrigin(?string $origin, ?string $referer, string $registeredDomain): ?string
    {
        $candidate = $origin;
        $fromOrigin = true;
        if (!$candidate) {
            $candidate = $referer;
            $fromOrigin = false;
        }
        if (!$candidate) {
            return null;
        }
        $p = parse_url($candidate);
        if (!is_array($p) || empty($p['scheme']) || !in_array(strtolower($p['scheme']), ['http', 'https'], true) || empty($p['host'])) {
            return null;
        }
        if (isset($p['port']) && (int) $p['port'] !== 80 && (int) $p['port'] !== 443) {
            return null;
        }
        $host = self::normalizeDomain((string) $p['host']);
        $site = self::normalizeDomain($registeredDomain);
        if ($host === null || $site === null) {
            return null;
        }
        $ok = ($host === $site)
            || ($host === 'www.' . $site)
            || ($site === 'www.' . $host);
        if (!$ok) {
            return null;
        }
        return $fromOrigin ? strtolower($p['scheme']) . '://' . $p['host']
            . (isset($p['port']) ? ':' . (int) $p['port'] : '') : null;
    }

    public static function applyCollectorCors(?string $allowedOrigin): void
    {
        if ($allowedOrigin !== null) {
            header('Access-Control-Allow-Origin: ' . $allowedOrigin);
            header('Access-Control-Allow-Methods: POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type');
            header('Access-Control-Max-Age: 600');
            header('Vary: Origin');
        }
        header('Access-Control-Allow-Credentials: false');
        header('Cross-Origin-Resource-Policy: cross-origin');
    }

    /* ---------------------------------------------------------------
     * SSRF & Probe Guard (Invariant 3)
     * ------------------------------------------------------------- */

    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (strpos($ip, ':') !== false) {
            return self::isPublicIpv6($ip);
        }
        $l = ip2long($ip);
        if ($l === false) {
            return false;
        }
        $blocks = [
            ['0.0.0.0', 8],       // "this network"
            ['10.0.0.0', 8],
            ['100.64.0.0', 10],   // CGNAT
            ['127.0.0.0', 8],     // loopback
            ['169.254.0.0', 16],  // link-local / cloud metadata
            ['172.16.0.0', 12],
            ['192.0.0.0', 24],    // IETF protocol
            ['192.0.2.0', 24],
            ['192.88.99.0', 24],  // 6to4 relay
            ['192.168.0.0', 16],
            ['198.18.0.0', 15],   // benchmarking
            ['198.51.100.0', 24],
            ['203.0.113.0', 24],
            ['224.0.0.0', 4],     // multicast
            ['240.0.0.0', 4],     // reserved
        ];
        foreach ($blocks as $b) {
            $base = ip2long($b[0]);
            $mask = ~((1 << (32 - $b[1])) - 1) & 0xFFFFFFFF;
            if (($l & $mask) === ($base & $mask)) {
                return false;
            }
        }
        return true;
    }

    private static function isPublicIpv6(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return false;
        }
        // IPv4-mapped ::ffff:a.b.c.d
        if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return self::isPublicIp(long2ip(unpack('N', substr($bin, 12, 4))[1]));
        }
        // IPv4-compatible ::a.b.c.d
        if (substr($bin, 0, 12) === str_repeat("\0", 12)) {
            return self::isPublicIp(long2ip(unpack('N', substr($bin, 12, 4))[1]));
        }
        // NAT64 64:ff9b::/96
        if (substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
            return self::isPublicIp(long2ip(unpack('N', substr($bin, 12, 4))[1]));
        }
        // 6to4 2002::/16 -> cek IPv4 tertanam
        if (substr($bin, 0, 2) === "\x20\x02") {
            return self::isPublicIp(long2ip(unpack('N', substr($bin, 2, 4))[1]));
        }
        // Teredo 2001:0000::/32
        if (substr($bin, 0, 4) === "\x20\x01\x00\x00") {
            return false;
        }
        // Dokumentasi 2001:db8::/32
        if (substr($bin, 0, 4) === "\x20\x01\x0d\xb8") {
            return false;
        }
        $first = unpack('n', substr($bin, 0, 2))[1];
        if ($first === 0) {                    // ::/8 (termasuk ::1)
            return false;
        }
        if (($first & 0xFE00) === 0xFC00) {    // fc00::/7 ULA
            return false;
        }
        if (($first & 0xFFC0) === 0xFE80) {    // fe80::/10 link-local
            return false;
        }
        if (($first & 0xFF00) === 0xFF00) {    // ff00::/8 multicast
            return false;
        }
        return true;
    }

    /** Validasi URL & resolusi DNS; melempar SecurityException bila tidak aman. */
    public static function validateTargetUrl(string $url): array
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            throw new SecurityException('URL tidak valid.');
        }
        $scheme = strtolower($p['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new SecurityException('Skema URL tidak diizinkan.');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            throw new SecurityException('URL dengan kredensial tidak diizinkan.');
        }
        $port = isset($p['port']) ? (int) $p['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port !== 80 && $port !== 443) {
            throw new SecurityException('Port selain 80/443 tidak diizinkan.');
        }
        $host = self::normalizeDomain((string) $p['host']);
        if ($host === null) {
            throw new SecurityException('Host tidak valid.');
        }
        $ips = self::resolveHost($host);
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new SecurityException('Target resolusi ke alamat IP privat/terlarang.');
            }
        }
        $path = isset($p['path']) && $p['path'] !== '' ? $p['path'] : '/';
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $authority = $host . ($port !== $defaultPort ? ':' . $port : '');
        $safe = $scheme . '://' . $authority . $path . (isset($p['query']) ? '?' . $p['query'] : '');
        return ['url' => $safe, 'host' => $host, 'port' => $port, 'ips' => $ips];
    }

    private static function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $ips = [];
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $r) {
                if (isset($r['ip'])) {
                    $ips[] = $r['ip'];
                } elseif (isset($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if (!$ips) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = $v4;
            }
        }
        if (!$ips) {
            throw new SecurityException('Gagal me-resolve DNS target.');
        }
        return array_values(array_unique($ips));
    }

    private static function resolveLocation(string $location, string $base): string
    {
        $p = parse_url($location);
        if (is_array($p) && !empty($p['host'])) {
            return $location;
        }
        $b = parse_url($base);
        $scheme = $b['scheme'] ?? 'https';
        $host = $b['host'] ?? '';
        $port = isset($b['port']) ? ':' . $b['port'] : '';
        $path = $location;
        if (isset($p['path']) && strpos($p['path'], '/') !== 0) {
            $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
            $path = $dir . $p['path'];
        }
        return $scheme . '://' . $host . $port . $path . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /**
     * Probe HTTP aman: SSRF guard per hop, timeout <=10s, batas 1 MB,
     * redirect manual max 3 (setiap hop divalidasi ulang).
     *
     * @return array{status:int,headers:array,body:string,url:string,latency_ms:int,error:?string,ip:?string}
     */
    public static function httpProbe(string $url, string $method = 'GET', array $headers = [], array $opts = []): array
    {
        $cfg = from_config();
        $connectMs = min(10000, (int) ($opts['connect_timeout'] ?? $cfg['probe_connect_timeout']) * 1000);
        $totalMs   = min(10000, (int) ($opts['total_timeout'] ?? $cfg['probe_total_timeout']) * 1000);
        $maxBytes  = min(1048576, (int) ($opts['max_bytes'] ?? $cfg['probe_max_bytes']));
        $maxHop    = min(3, (int) ($opts['max_redirects'] ?? $cfg['probe_max_redirects']));

        $start = microtime(true);
        $current = $url;
        $result = ['status' => 0, 'headers' => [], 'body' => '', 'url' => $url, 'latency_ms' => 0, 'error' => null, 'ip' => null];

        for ($hop = 0; $hop <= $maxHop; $hop++) {
            try {
                $v = self::validateTargetUrl($current);
            } catch (SecurityException $e) {
                $result['error'] = $e->getMessage();
                $result['latency_ms'] = (int) round((microtime(true) - $start) * 1000);
                return $result;
            }
            $ch = curl_init($v['url']);
            $respHeaders = [];
            $body = '';
            $tooBig = false;
            $curlHeaders = [];

            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST       => $method,
                CURLOPT_FOLLOWLOCATION      => false,
                CURLOPT_CONNECTTIMEOUT_MS   => $connectMs,
                CURLOPT_TIMEOUT_MS          => $totalMs,
                CURLOPT_MAXREDIRS           => 0,
                CURLOPT_SSL_VERIFYPEER      => true,
                CURLOPT_SSL_VERIFYHOST      => 2,
                CURLOPT_ENCODING            => '',
                CURLOPT_HEADER              => false,
                CURLOPT_NOSIGNAL            => 1,
                CURLOPT_PROTOCOLS           => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS     => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_USERAGENT           => 'FromAudit/1.0 (+https://from-analytics; privacy-first)',
                CURLOPT_RETURNTRANSFER      => false,
                CURLOPT_WRITEFUNCTION       => function ($ch, $chunk) use (&$body, &$tooBig, $maxBytes) {
                    if (strlen($body) + strlen($chunk) > $maxBytes) {
                        $tooBig = true;
                        return 0; // hentikan transfer
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION      => function ($ch, $hLine) use (&$respHeaders, &$curlHeaders) {
                    $len = strlen($hLine);
                    $trim = trim($hLine);
                    if (stripos($trim, 'HTTP/') === 0) {
                        $curlHeaders = [];
                    } elseif (strpos($trim, ':') !== false) {
                        list($k, $val) = explode(':', $trim, 2);
                        $curlHeaders[strtolower(trim($k))] = trim($val);
                    }
                    $respHeaders = $curlHeaders;
                    return $len;
                },
            ]);
            if ($headers) {
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            }
            // Pin DNS ke IP tervalidasi (mitigasi DNS rebinding)
            $pinIp = null;
            foreach ($v['ips'] as $ip) {
                if (strpos($ip, ':') === false) {
                    $pinIp = $ip;
                    break;
                }
            }
            if ($pinIp !== null) {
                curl_setopt($ch, CURLOPT_RESOLVE, [$v['host'] . ':' . $v['port'] . ':' . $pinIp]);
                curl_setopt($ch, CURLOPT_DNS_USE_GLOBAL_CACHE, false);
            }

            curl_exec($ch);
            $errNo = curl_errno($ch);
            $err   = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($tooBig) {
                $result['error'] = 'Respons melebihi batas 1 MB.';
                break;
            }
            if ($errNo !== 0) {
                $result['error'] = 'Koneksi gagal: ' . $err;
                break;
            }
            $result['status'] = $status;
            $result['headers'] = $respHeaders;
            $result['body'] = $body;
            $result['url'] = $v['url'];
            $result['ip'] = $pinIp;

            if (in_array($status, [301, 302, 303, 307, 308], true) && !empty($respHeaders['location']) && $hop < $maxHop) {
                $current = self::resolveLocation($respHeaders['location'], $v['url']);
                continue;
            }
            break;
        }
        $result['latency_ms'] = (int) round((microtime(true) - $start) * 1000);
        return $result;
    }

    /* ---------------------------------------------------------------
     * Rate limit berbasis DB (hemat inode, multi-process safe)
     * ------------------------------------------------------------- */

    public static function rateLimit(string $key, int $max, int $windowSec = 60): bool
    {
        $win = (int) floor(time() / $windowSec);
        $bucket = substr(hash('sha256', $key), 0, 40) . ':' . $win;
        Database::q(
            'INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1',
            [$bucket, $win]
        );
        $hits = (int) Database::scalar('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $win]);
        return $hits <= $max;
    }
}
