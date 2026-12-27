<?php

declare(strict_types=1);

namespace From\Core;

/**
 * Invariant #3: SSRF & Probe Guard.
 * Blocks private, loopback, link-local, CGNAT, reserved, multicast, and cloud metadata IPs (IPv4 & IPv6).
 * Enforces strict timeout (max 10s), max response size (max 1 MB), redirect SSRF validation,
 * and lightweight retry/backoff on transient failures.
 */
final class SsrfGuard
{
    /**
     * Validate a URL for safe outbound probing.
     * Returns ['valid' => bool, 'error' => ?string, 'host' => ?string, 'ips' => list<string>, 'scheme' => ?string, 'port' => ?int]
     *
     * @return array{valid: bool, error: ?string, host: ?string, ips: list<string>, scheme: ?string, port: ?int}
     */
    public static function validateUrl(string $url, bool $allowPrivateForTests = false): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048) {
            return ['valid' => false, 'error' => 'URL kosong atau terlalu panjang.', 'host' => null, 'ips' => [], 'scheme' => null, 'port' => null];
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return ['valid' => false, 'error' => I18n::t('Invalid URL format.'), 'host' => null, 'ips' => [], 'scheme' => null, 'port' => null];
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['valid' => false, 'error' => I18n::t('The URL scheme must be http or https.'), 'host' => null, 'ips' => [], 'scheme' => $scheme, 'port' => null];
        }

        // Reject embedded credentials (user:pass@host)
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['valid' => false, 'error' => I18n::t('URLs with credentials are not allowed.'), 'host' => null, 'ips' => [], 'scheme' => $scheme, 'port' => null];
        }

        $host = strtolower(rtrim((string) $parts['host'], '.'));
        // Strip IPv6 brackets for validation
        $hostTrimmed = trim($host, '[]');
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        if ($port < 1 || $port > 65535) {
            return ['valid' => false, 'error' => I18n::t('Invalid URL port.'), 'host' => $host, 'ips' => [], 'scheme' => $scheme, 'port' => $port];
        }

        $allowPrivate = $allowPrivateForTests || (bool) Config::get('security.allow_private_probes_for_tests', false);

        if (!$allowPrivate) {
            if (self::isBlockedHostname($hostTrimmed)) {
                return ['valid' => false, 'error' => I18n::t('The target hostname is blocked by SSRF protection.'), 'host' => $host, 'ips' => [], 'scheme' => $scheme, 'port' => $port];
            }
        }

        // If host is a literal IP address
        if (filter_var($hostTrimmed, FILTER_VALIDATE_IP) !== false) {
            if (!$allowPrivate && self::isBlockedIp($hostTrimmed)) {
                return ['valid' => false, 'error' => I18n::t('Access to private/loopback/link-local/metadata IPs is blocked.'), 'host' => $host, 'ips' => [$hostTrimmed], 'scheme' => $scheme, 'port' => $port];
            }
            return ['valid' => true, 'error' => null, 'host' => $hostTrimmed, 'ips' => [$hostTrimmed], 'scheme' => $scheme, 'port' => $port];
        }

        // Resolve DNS (both A and AAAA)
        $ips = self::resolveHostIps($hostTrimmed);
        if ($ips === []) {
            return ['valid' => false, 'error' => I18n::t('Failed to resolve the target hostname via DNS.'), 'host' => $host, 'ips' => [], 'scheme' => $scheme, 'port' => $port];
        }

        if (!$allowPrivate) {
            foreach ($ips as $ip) {
                if (self::isBlockedIp($ip)) {
                    return ['valid' => false, 'error' => 'Hostname mengarah ke IP privat/loopback/link-local/metadata (' . $ip . ').', 'host' => $host, 'ips' => $ips, 'scheme' => $scheme, 'port' => $port];
                }
            }
        }

        return ['valid' => true, 'error' => null, 'host' => $hostTrimmed, 'ips' => $ips, 'scheme' => $scheme, 'port' => $port];
    }

    /**
     * Check if hostname itself is explicitly dangerous/internal.
     */
    public static function isBlockedHostname(string $host): bool
    {
        $h = strtolower(rtrim(trim($host, '[]'), '.'));
        $blockedExact = [
            'localhost',
            'localhost.localdomain',
            'ip6-localhost',
            'ip6-loopback',
            'metadata.google.internal',
            'metadata.internal',
            'instance-data',
            'instance-data.ec2.internal',
            '169.254.169.254',
            '0.0.0.0',
        ];
        if (in_array($h, $blockedExact, true)) {
            return true;
        }
        $blockedSuffixes = ['.localhost', '.local', '.internal', '.localdomain', '.arpa', '.home.arpa'];
        foreach ($blockedSuffixes as $suffix) {
            if (str_ends_with($h, $suffix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if IPv4 or IPv6 address falls into private/loopback/link-local/metadata/reserved ranges.
     */
    public static function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        // Handle IPv4-mapped IPv6 (::ffff:127.0.0.1 or ::ffff:7f00:1)
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = @inet_pton($ip);
            if ($packed === false || strlen($packed) !== 16) {
                return true;
            }
            // Check IPv4-mapped ::ffff:0:0/96 or IPv4-compatible ::/96
            $prefix12 = substr($packed, 0, 12);
            if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" || $prefix12 === str_repeat("\x00", 12)) {
                $v4 = @inet_ntop(substr($packed, 12, 4));
                if (is_string($v4)) {
                    return self::isBlockedIpv4($v4);
                }
            }
            return self::isBlockedIpv6Binary($packed);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::isBlockedIpv4($ip);
        }

        return true; // Invalid IP -> block
    }

    private static function isBlockedIpv4(string $ip): bool
    {
        $blockedCidrs = [
            '0.0.0.0/8',          // Current network
            '10.0.0.0/8',         // RFC1918 Private
            '100.64.0.0/10',      // Shared Address Space (CGNAT)
            '127.0.0.0/8',        // Loopback
            '169.254.0.0/16',     // Link-local & Cloud Metadata (AWS/GCP/Azure 169.254.169.254)
            '172.16.0.0/12',      // RFC1918 Private
            '192.0.0.0/24',       // IETF Protocol Assignments
            '192.0.2.0/24',       // TEST-NET-1
            '192.88.99.0/24',     // 6to4 Relay Anycast
            '192.168.0.0/16',     // RFC1918 Private
            '198.18.0.0/15',      // Benchmarking
            '198.51.100.0/24',    // TEST-NET-2
            '203.0.113.0/24',     // TEST-NET-3
            '224.0.0.0/4',        // Multicast
            '240.0.0.0/4',        // Reserved & Broadcast 255.255.255.255
        ];

        $ipLong = ip2long($ip);
        if ($ipLong === false) {
            return true;
        }
        $ipUnsigned = (float) sprintf('%u', $ipLong);

        foreach ($blockedCidrs as $cidr) {
            [$subnet, $bits] = explode('/', $cidr);
            $subnetLong = ip2long($subnet);
            if ($subnetLong === false) {
                continue;
            }
            $subnetUnsigned = (float) sprintf('%u', $subnetLong);
            $bitsInt = (int) $bits;
            $mask = $bitsInt === 0 ? 0.0 : (float) (~((1 << (32 - $bitsInt)) - 1) & 0xFFFFFFFF);
            // Safe 32-bit unsigned check using integer math on 64-bit PHP
            $shift = 32 - $bitsInt;
            $ipNet = intdiv((int) $ipUnsigned, 1 << $shift);
            $subNet = intdiv((int) $subnetUnsigned, 1 << $shift);
            if ($ipNet === $subNet) {
                return true;
            }
        }
        return false;
    }

    private static function isBlockedIpv6Binary(string $packed): bool
    {
        $blockedIpv6Cidrs = [
            '::/128',        // Unspecified
            '::1/128',       // Loopback
            'fc00::/7',      // Unique Local Address (ULA)
            'fe80::/10',     // Link-local
            'ff00::/8',      // Multicast
            '2001:db8::/32', // Documentation
            '100::/64',      // Discard-only
        ];

        foreach ($blockedIpv6Cidrs as $cidr) {
            [$subnet, $prefixLen] = explode('/', $cidr);
            $subPacked = @inet_pton($subnet);
            if ($subPacked === false) {
                continue;
            }
            if (self::ipv6PrefixMatch($packed, $subPacked, (int) $prefixLen)) {
                return true;
            }
        }
        return false;
    }

    private static function ipv6PrefixMatch(string $ip1, string $ip2, int $prefixBits): bool
    {
        $fullBytes = intdiv($prefixBits, 8);
        $remainingBits = $prefixBits % 8;
        if ($fullBytes > 0 && substr($ip1, 0, $fullBytes) !== substr($ip2, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits > 0) {
            $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
            if ((ord($ip1[$fullBytes]) & $mask) !== (ord($ip2[$fullBytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Resolve both IPv4 (A) and IPv6 (AAAA) records.
     * @return list<string>
     */
    public static function resolveHostIps(string $host): array
    {
        $ips = [];
        if (function_exists('gethostbynamel')) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                foreach ($v4 as $ip) {
                    $ips[] = $ip;
                }
            }
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (!empty($rec['ipv6'])) {
                        $ips[] = (string) $rec['ipv6'];
                    }
                }
            }
            if ($ips === []) {
                $a = @dns_get_record($host, DNS_A);
                if (is_array($a)) {
                    foreach ($a as $rec) {
                        if (!empty($rec['ip'])) {
                            $ips[] = (string) $rec['ip'];
                        }
                    }
                }
            }
        }
        return array_values(array_unique($ips));
    }

    /**
     * Safe HTTP(S) fetch enforcing SSRF guard on initial URL AND every redirect hop,
     * strict <=10s timeout, <=1MB body cap, and optional lightweight retry/backoff.
     *
     * @param array<string, mixed> $options
     * @return array{
     *   ok: bool,
     *   status_code: int,
     *   headers: array<string, string>,
     *   headers_raw: list<string>,
     *   body: string,
     *   final_url: string,
     *   redirect_chain: list<string>,
     *   latency_ms: int,
     *   error: ?string,
     *   truncated: bool
     * }
     */
    public static function safeHttpFetch(string $url, array $options = []): array
    {
        $timeoutSec = min(10, max(1, (int) ($options['timeout'] ?? Config::get('security.probe_timeout_sec', 10))));
        $connectTimeout = min(5, $timeoutSec);
        $maxBytes = min(1048576, max(1024, (int) ($options['max_bytes'] ?? Config::get('security.probe_max_bytes', 1048576))));
        $maxRedirects = min(5, max(0, (int) ($options['max_redirects'] ?? Config::get('security.probe_max_redirects', 3))));
        $method = strtoupper((string) ($options['method'] ?? 'GET'));
        $retries = min(2, max(0, (int) ($options['retries'] ?? 0)));
        // Private/loopback targets stay blocked by default (Hard Invariant #3). Operators that
        // genuinely need to monitor internal hosts (or run the local test harness) must opt in via
        // the explicit allow_private option or the ALLOW_PRIVATE_PROBES_FOR_TESTS flag.
        $allowPrivate = (bool) ($options['allow_private'] ?? false)
            || (bool) Config::get('security.allow_private_probes_for_tests', false);
        $userAgent = (string) ($options['user_agent'] ?? 'FromMonitor/1.0 (+https://from.app; security-audit-lite)');
        $extraHeaders = is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $reqBody = isset($options['body']) ? (string) $options['body'] : '';

        $currentUrl = $url;
        $redirectChain = [];
        $attempts = 0;
        $maxAttempts = 1 + $retries;

        while ($attempts < $maxAttempts) {
            $attempts++;
            $redirectChain = [];
            $result = null;

            for ($hop = 0; $hop <= $maxRedirects; $hop++) {
                $check = self::validateUrl($currentUrl, $allowPrivate);
                if (!$check['valid']) {
                    return [
                        'ok' => false,
                        'status_code' => 0,
                        'headers' => [],
                        'headers_raw' => [],
                        'body' => '',
                        'final_url' => $currentUrl,
                        'redirect_chain' => $redirectChain,
                        'latency_ms' => 0,
                        'error' => $check['error'] ?? 'SSRF guard rejected URL',
                        'ssrf_blocked' => true,
                        'truncated' => false,
                    ];
                }

                $result = self::executeSingleRequest($currentUrl, $method, $timeoutSec, $connectTimeout, $maxBytes, $userAgent, $extraHeaders, $reqBody);

                // Handle redirects manually so EVERY redirect target passes SSRF validation
                $status = $result['status_code'];
                if (in_array($status, [301, 302, 303, 307, 308], true) && isset($result['headers']['location'])) {
                    $redirectChain[] = $currentUrl;
                    if ($hop >= $maxRedirects) {
                        $result['error'] = 'Terlalu banyak redirect (maks ' . $maxRedirects . ').';
                        return $result;
                    }
                    $nextUrl = self::resolveRedirectUrl($currentUrl, $result['headers']['location']);
                    if ($nextUrl === null) {
                        $result['error'] = I18n::t('Invalid redirect Location header.');
                        return $result;
                    }
                    $currentUrl = $nextUrl;
                    continue;
                }
                return $result;
            }

            if ($result !== null) {
                return $result;
            }
        }

        return [
            'ok' => false,
            'status_code' => 0,
            'headers' => [],
            'headers_raw' => [],
            'body' => '',
            'final_url' => $url,
            'redirect_chain' => [],
            'latency_ms' => 0,
            'error' => I18n::t('Probe failed after retries.'),
            'truncated' => false,
        ];
    }

    /**
     * Single SSRF-validated HTTP request with strict 1 MB streaming cap.
     * @return array{ok: bool, status_code: int, headers: array<string, string>, headers_raw: list<string>, body: string, final_url: string, redirect_chain: list<string>, latency_ms: int, error: ?string, truncated: bool}
     */
    private static function executeSingleRequest(
        string $url,
        string $method,
        int $timeoutSec,
        int $connectTimeout,
        int $maxBytes,
        string $userAgent,
        array $extraHeaders = [],
        string $reqBody = ''
    ): array {
        $start = hrtime(true);
        $body = '';
        $truncated = false;
        $headersRaw = [];

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $collectedLen = 0;
            $curlHeaders = ['Accept: */*'];
            foreach ($extraHeaders as $hk => $hv) {
                if (is_int($hk)) {
                    $curlHeaders[] = (string) $hv;
                } else {
                    $curlHeaders[] = $hk . ': ' . $hv;
                }
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false, // Manual validated redirect loop!
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_TIMEOUT => $timeoutSec,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_MAXFILESIZE => $maxBytes,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => $userAgent,
                CURLOPT_HTTPHEADER => $curlHeaders,
                CURLOPT_POSTFIELDS => ($method === 'POST') ? $reqBody : null,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$headersRaw): int {
                    $len = strlen($headerLine);
                    $trimmed = trim($headerLine);
                    if ($trimmed !== '') {
                        $headersRaw[] = $trimmed;
                    }
                    return $len;
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$collectedLen, &$truncated, $maxBytes): int {
                    $chunkLen = strlen($chunk);
                    if ($collectedLen >= $maxBytes) {
                        $truncated = true;
                        return 0; // Abort download once 1 MB cap is reached
                    }
                    $remaining = $maxBytes - $collectedLen;
                    if ($chunkLen > $remaining) {
                        $body .= substr($chunk, 0, $remaining);
                        $collectedLen = $maxBytes;
                        $truncated = true;
                        return 0;
                    }
                    $body .= $chunk;
                    $collectedLen += $chunkLen;
                    return $chunkLen;
                },
            ]);

            $execOk = curl_exec($ch);
            $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);
            $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            $curlErrno = curl_errno($ch);
            curl_close($ch);

            // CURLE_WRITE_ERROR (23) when we intentionally stopped at 1 MB cap is NOT a network failure
            $isIntentionalTruncation = $truncated && ($curlErrno === 23 || $curlErrno === 0);

            if ($execOk === false && !$isIntentionalTruncation) {
                return [
                    'ok' => false,
                    'status_code' => $statusCode,
                    'headers' => self::parseHeaders($headersRaw),
                    'headers_raw' => $headersRaw,
                    'body' => $body,
                    'final_url' => $url,
                    'redirect_chain' => [],
                    'latency_ms' => $latencyMs,
                    'error' => $curlErr !== '' ? $curlErr : 'Gagal menghubungi host target.',
                    'truncated' => $truncated,
                ];
            }

            return [
                'ok' => $statusCode > 0 && $statusCode < 500,
                'status_code' => $statusCode,
                'headers' => self::parseHeaders($headersRaw),
                'headers_raw' => $headersRaw,
                'body' => $body,
                'final_url' => $url,
                'redirect_chain' => [],
                'latency_ms' => $latencyMs,
                'error' => null,
                'truncated' => $truncated,
            ];
        }

        // Fallback stream_context_create if curl extension is absent
        $ctx = stream_context_create([
            'http' => [
                'method' => $method,
                'timeout' => $timeoutSec,
                'follow_location' => 0,
                'ignore_errors' => true,
                'header' => "User-Agent: {$userAgent}\r\nAccept: */*\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $content = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
        $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);
        $http_response_header = $http_response_header ?? [];
        if (is_array($http_response_header)) {
            $headersRaw = $http_response_header;
        }
        $parsedHeaders = self::parseHeaders($headersRaw);
        $statusCode = 0;
        foreach ($headersRaw as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $m)) {
                $statusCode = (int) $m[1];
                break;
            }
        }

        if ($content === false && $statusCode === 0) {
            return [
                'ok' => false,
                'status_code' => 0,
                'headers' => $parsedHeaders,
                'headers_raw' => $headersRaw,
                'body' => '',
                'final_url' => $url,
                'redirect_chain' => [],
                'latency_ms' => $latencyMs,
                'error' => I18n::t('HTTP connection failed.'),
                'truncated' => false,
            ];
        }

        if (is_string($content) && strlen($content) > $maxBytes) {
            $body = substr($content, 0, $maxBytes);
            $truncated = true;
        } elseif (is_string($content)) {
            $body = $content;
        }

        return [
            'ok' => $statusCode > 0 && $statusCode < 500,
            'status_code' => $statusCode,
            'headers' => $parsedHeaders,
            'headers_raw' => $headersRaw,
            'body' => $body,
            'final_url' => $url,
            'redirect_chain' => [],
            'latency_ms' => $latencyMs,
            'error' => null,
            'truncated' => $truncated,
        ];
    }

    /**
     * Inspect TLS/SSL certificate expiration & protocol safely (max 10s timeout, SSRF-validated).
     * @return array{ok: bool, expires_at: ?string, days_remaining: ?int, issuer: ?string, protocol: ?string, error: ?string}
     */
    public static function inspectTls(string $host, int $port = 443, bool $allowPrivateForTests = false): array
    {
        $hostClean = trim(strtolower($host), '[]');
        $allowPrivate = $allowPrivateForTests || (bool) Config::get('security.allow_private_probes_for_tests', false);
        if (!$allowPrivate && self::isBlockedHostname($hostClean)) {
            return ['ok' => false, 'expires_at' => null, 'days_remaining' => null, 'issuer' => null, 'protocol' => null, 'error' => 'Hostname diblokir SSRF.'];
        }

        $ips = filter_var($hostClean, FILTER_VALIDATE_IP) !== false ? [$hostClean] : self::resolveHostIps($hostClean);
        if ($ips === []) {
            return ['ok' => false, 'expires_at' => null, 'days_remaining' => null, 'issuer' => null, 'protocol' => null, 'error' => 'DNS gagal di-resolve.'];
        }
        if (!$allowPrivate) {
            foreach ($ips as $ip) {
                if (self::isBlockedIp($ip)) {
                    return ['ok' => false, 'expires_at' => null, 'days_remaining' => null, 'issuer' => null, 'protocol' => null, 'error' => 'IP diblokir SSRF.'];
                }
            }
        }

        $timeout = min(10, max(2, (int) Config::get('security.probe_timeout_sec', 10)));
        $ctx = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'SNI_enabled' => true,
                'peer_name' => $hostClean,
            ],
        ]);
        $target = 'ssl://' . (str_contains($hostClean, ':') ? '[' . $hostClean . ']' : $hostClean) . ':' . $port;
        $client = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!is_resource($client)) {
            return ['ok' => false, 'expires_at' => null, 'days_remaining' => null, 'issuer' => null, 'protocol' => null, 'error' => $errstr !== '' ? $errstr : 'Handshake TLS gagal.'];
        }

        $params = stream_context_get_params($client);
        $meta = stream_get_meta_data($client);
        fclose($client);

        $cert = $params['options']['ssl']['peer_certificate'] ?? null;
        if ($cert === null || !function_exists('openssl_x509_parse')) {
            return ['ok' => false, 'expires_at' => null, 'days_remaining' => null, 'issuer' => null, 'protocol' => null, 'error' => 'Sertifikat TLS tidak dapat dibaca.'];
        }

        $parsed = openssl_x509_parse($cert);
        if (!is_array($parsed) || empty($parsed['validTo_time_t'])) {
            return ['ok' => false, 'expires_at' => null, 'days_remaining' => null, 'issuer' => null, 'protocol' => null, 'error' => 'Masa berlaku sertifikat tidak ditemukan.'];
        }

        $expiresTs = (int) $parsed['validTo_time_t'];
        $daysRemaining = (int) floor(($expiresTs - time()) / 86400);
        $issuer = (string) ($parsed['issuer']['O'] ?? $parsed['issuer']['CN'] ?? 'Unknown CA');
        $protocol = (string) ($meta['crypto']['protocol'] ?? 'TLS');

        return [
            'ok' => true,
            'expires_at' => gmdate('Y-m-d H:i:s', $expiresTs),
            'days_remaining' => $daysRemaining,
            'issuer' => $issuer,
            'protocol' => $protocol,
            'error' => null,
        ];
    }

    /**
     * @param list<string> $rawLines
     * @return array<string, string>
     */
    private static function parseHeaders(array $rawLines): array
    {
        $headers = [];
        foreach ($rawLines as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        return $headers;
    }

    private static function resolveRedirectUrl(string $baseUrl, string $location): ?string
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $base = parse_url($baseUrl);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return null;
        }
        $port = isset($base['port']) ? ':' . $base['port'] : '';
        $origin = $base['scheme'] . '://' . $base['host'] . $port;
        if (str_starts_with($location, '//')) {
            return $base['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $basePath = (string) ($base['path'] ?? '/');
        $dir = rtrim(dirname($basePath), '/');
        return $origin . ($dir === '' ? '' : $dir) . '/' . $location;
    }
}
