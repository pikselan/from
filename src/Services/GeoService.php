<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\Logger;

/**
 * Privacy-first GeoIP resolution (MaxMind GeoLite2 .mmdb + CDN header fallback)
 * and lightweight pure-PHP User-Agent / Bot classification.
 *
 * Note: IP addresses are only inspected transiently in memory and are NEVER stored in DB tables.
 */
final class GeoService
{
    /** @var array<string, mixed> */
    private static array $mmdbCache = [];

    /**
     * Resolve country_code (ISO-2) and city name for transient $ip.
     * Priority:
     *   1) MaxMind GeoLite2-City.mmdb (if installed in storage/geoip/)
     *   2) MaxMind GeoLite2-Country.mmdb (if installed in storage/geoip/)
     *   3) CDN / reverse-proxy GeoIP headers (Cloudflare, Vercel, CloudFront, Nginx/GeoIP2)
     *
     * @param array<string, mixed> $server
     * @return array{country_code: string, city: string, source: string}
     */
    public static function resolve(string $ip, array $server = []): array
    {
        // 1. Try MaxMind GeoLite2 City MMDB
        $cityPath = (string) Config::get('geoip.mmdb_city_path', '');
        if ($cityPath !== '' && is_file($cityPath) && is_readable($cityPath)) {
            $rec = self::lookupMmdb($cityPath, $ip);
            if ($rec !== null) {
                $cc = strtoupper(substr((string) ($rec['country']['iso_code'] ?? $rec['registered_country']['iso_code'] ?? 'XX'), 0, 2));
                $cityNames = $rec['city']['names'] ?? [];
                $city = (string) ($cityNames['id'] ?? $cityNames['en'] ?? 'Unknown');
                if ($city !== '' || $cc !== 'XX') {
                    return [
                        'country_code' => self::sanitizeCountry($cc),
                        'city' => self::sanitizeCity($city),
                        'source' => 'mmdb_city',
                    ];
                }
            }
        }

        // 2. Try MaxMind GeoLite2 Country MMDB
        $countryPath = (string) Config::get('geoip.mmdb_country_path', '');
        if ($countryPath !== '' && is_file($countryPath) && is_readable($countryPath)) {
            $rec = self::lookupMmdb($countryPath, $ip);
            if ($rec !== null) {
                $cc = strtoupper(substr((string) ($rec['country']['iso_code'] ?? $rec['registered_country']['iso_code'] ?? 'XX'), 0, 2));
                if ($cc !== '' && $cc !== 'XX') {
                    return [
                        'country_code' => self::sanitizeCountry($cc),
                        'city' => 'Unknown',
                        'source' => 'mmdb_country',
                    ];
                }
            }
        }

        // 3. Fallback to CDN / reverse-proxy headers (Cloudflare, Vercel, CloudFront, Fastly, Custom)
        $cc = self::firstHeader($server, [
            'HTTP_CF_IPCOUNTRY',
            'HTTP_CLOUDFRONT_VIEWER_COUNTRY',
            'HTTP_X_VERCEL_IP_COUNTRY',
            'HTTP_X_GEO_COUNTRY',
            'HTTP_X_COUNTRY_CODE',
            'HTTP_GEOIP_COUNTRY_CODE',
        ]);
        $city = self::firstHeader($server, [
            'HTTP_CF_IPCITY',
            'HTTP_X_VERCEL_IP_CITY',
            'HTTP_X_GEO_CITY',
            'HTTP_CITY',
            'HTTP_GEOIP_CITY',
        ]);
        if ($city !== null) {
            $city = rawurldecode($city);
        }

        if ($cc !== null || $city !== null) {
            return [
                'country_code' => self::sanitizeCountry($cc ?? 'XX'),
                'city' => self::sanitizeCity($city ?? 'Unknown'),
                'source' => 'cdn',
            ];
        }

        return [
            'country_code' => 'XX',
            'city' => 'Unknown',
            'source' => 'none',
        ];
    }

    /**
     * Parse User-Agent into device_type, browser, and OS.
     *
     * @return array{device_type: string, browser: string, os: string}
     */
    public static function parseUserAgent(string $ua): array
    {
        $u = strtolower($ua);

        // Device type
        $device = 'desktop';
        if (preg_match('/ipad|tablet|kindle|silk|playbook|nexus\s*(?:7|9|10)|sm-t\d/i', $ua)) {
            $device = 'tablet';
        } elseif (preg_match('/mobile|iphone|ipod|android.*mobile|windows phone|blackberry|opera mini|iemobile/i', $ua)) {
            $device = 'mobile';
        } elseif (str_contains($u, 'android')) {
            $device = str_contains($u, 'mobile') ? 'mobile' : 'tablet';
        }

        // Browser
        $browser = 'Other';
        if (str_contains($u, 'edg/') || str_contains($u, 'edge/')) {
            $browser = 'Edge';
        } elseif (str_contains($u, 'opr/') || str_contains($u, 'opera')) {
            $browser = 'Opera';
        } elseif (str_contains($u, 'samsungbrowser')) {
            $browser = 'Samsung Internet';
        } elseif (str_contains($u, 'brave')) {
            $browser = 'Brave';
        } elseif (str_contains($u, 'vivaldi')) {
            $browser = 'Vivaldi';
        } elseif (str_contains($u, 'firefox') || str_contains($u, 'fxios')) {
            $browser = 'Firefox';
        } elseif (str_contains($u, 'chrome') || str_contains($u, 'crios')) {
            $browser = 'Chrome';
        } elseif (str_contains($u, 'safari')) {
            $browser = 'Safari';
        }

        // Operating System
        $os = 'Other';
        if (str_contains($u, 'windows nt') || str_contains($u, 'win64') || str_contains($u, 'win32')) {
            $os = 'Windows';
        } elseif (str_contains($u, 'iphone') || str_contains($u, 'ipad') || str_contains($u, 'ipod')) {
            $os = 'iOS';
        } elseif (str_contains($u, 'mac os x') || str_contains($u, 'macintosh')) {
            $os = 'macOS';
        } elseif (str_contains($u, 'android')) {
            $os = 'Android';
        } elseif (str_contains($u, 'cros')) {
            $os = 'ChromeOS';
        } elseif (str_contains($u, 'linux') || str_contains($u, 'x11')) {
            $os = 'Linux';
        }

        return [
            'device_type' => $device,
            'browser' => $browser,
            'os' => $os,
        ];
    }

    /**
     * Detect bots, crawlers, headless browsers, CLI HTTP clients, and synthetic probes.
     */
    public static function isBot(string $ua, bool $webdriver = false): bool
    {
        if ($webdriver) {
            return true;
        }
        $trimmed = trim($ua);
        if ($trimmed === '' || strlen($trimmed) < 8) {
            return true;
        }
        return (bool) preg_match(
            '/bot|crawl|spider|slurp|mediapartners|bingpreview|headless|phantomjs|selenium|puppeteer|playwright|lighthouse|pagespeed|pingdom|uptimerobot|statuscake|curl\/|wget\/|python-requests|python-urllib|go-http-client|java\/|okhttp|libwww-pearl|httpclient|axios\/|node-fetch|scrapy|ahrefs|semrush|mj12|dotbot|bytespider|gptbot|claudebot|ccbot|applebot|facebookexternalhit/i',
            $trimmed
        );
    }

    /**
     * Nama robot/crawler yang mudah dibaca dari User-Agent (untuk laporan "Robots/Spiders").
     */
    public static function botName(string $ua, bool $webdriver = false): string
    {
        $trimmed = trim($ua);
        $known = [
            'Googlebot' => '/googlebot|google-?inspectiontool|mediapartners-google|adsbot-google/i',
            'Bingbot' => '/bingbot|bingpreview|msnbot/i',
            'YandexBot' => '/yandex(bot)?/i',
            'Baidu Spider' => '/baiduspider|bytespider/i',
            'DuckDuckBot' => '/duckduckbot/i',
            'AhrefsBot' => '/ahrefs/i',
            'SemrushBot' => '/semrush/i',
            'MJ12bot' => '/mj12/i',
            'DotBot' => '/dotbot/i',
            'GPTBot (OpenAI)' => '/gptbot|chatgpt-user|oai-searchbot/i',
            'ClaudeBot (Anthropic)' => '/claudebot|anthropic-ai|claude-web/i',
            'CCBot (Common Crawl)' => '/ccbot/i',
            'Applebot' => '/applebot/i',
            'Facebook Crawler' => '/facebookexternalhit|facebookcatalog/i',
            'LinkedInBot' => '/linkedinbot/i',
            'Twitterbot' => '/twitterbot/i',
            'Uptime Robot' => '/uptimerobot/i',
            'Pingdom' => '/pingdom/i',
            'StatusCake' => '/statuscake/i',
            'Lighthouse' => '/lighthouse|pagespeed/i',
            'Headless Chrome' => '/headlesschrome|headless/i',
            'PhantomJS' => '/phantomjs/i',
            'Selenium' => '/selenium/i',
            'Puppeteer' => '/puppeteer/i',
            'Playwright' => '/playwright/i',
            'curl' => '/curl\//i',
            'wget' => '/wget\//i',
            'Python requests' => '/python-requests|python-urllib|aiohttp/i',
            'Go HTTP client' => '/go-http-client/i',
            'Java HTTP client' => '/java\/|okhttp|httpclient/i',
            'Node fetch/axios' => '/node-fetch|axios\//i',
            'Scrapy' => '/scrapy/i',
            'Generic bot' => '/bot|crawl|spider|slurp/i',
        ];
        if ($webdriver) {
            return 'Headless (webdriver)';
        }
        if ($trimmed === '' || strlen($trimmed) < 8) {
            return 'Unknown client';
        }
        foreach ($known as $name => $pattern) {
            if (preg_match($pattern, $trimmed) === 1) {
                return $name;
            }
        }
        return 'Other bot';
    }

    /**
     * Lookup IP in MaxMind .mmdb file using either Composer MaxMind\Db\Reader or built-in pure-PHP MMDB reader.
     * @return array<string, mixed>|null
     */
    public static function lookupMmdb(string $mmdbPath, string $ip): ?array
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        try {
            if (class_exists('\\MaxMind\\Db\\Reader')) {
                $cacheKey = 'ext:' . $mmdbPath;
                if (!isset(self::$mmdbCache[$cacheKey])) {
                    $cls = '\\MaxMind\\Db\\Reader';
                    self::$mmdbCache[$cacheKey] = new $cls($mmdbPath);
                }
                $res = self::$mmdbCache[$cacheKey]->get($ip);
                return is_array($res) ? $res : null;
            }

            // Built-in lightweight MaxMind DB v2 binary reader (no Composer needed)
            $reader = self::loadBuiltinMmdb($mmdbPath);
            if ($reader === null) {
                return null;
            }
            return self::builtinMmdbGet($reader, $ip);
        } catch (\Throwable $e) {
            Logger::warning('geoip', 'MMDB lookup failed, falling back to CDN headers', ['file' => basename($mmdbPath), 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * @return array{raw: string, node_count: int, record_size: int, ip_version: int, tree_size: int, data_base: int}|null
     */
    private static function loadBuiltinMmdb(string $path): ?array
    {
        $cacheKey = 'builtin:' . $path;
        if (isset(self::$mmdbCache[$cacheKey])) {
            return self::$mmdbCache[$cacheKey];
        }
        $size = @filesize($path);
        if ($size === false || $size < 128 || $size > 64 * 1024 * 1024) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || strlen($raw) < 128) {
            return null;
        }
        $marker = "\xab\xcd\xefMaxMind.com";
        $pos = strrpos($raw, $marker);
        if ($pos === false) {
            return null;
        }
        $metaOffset = $pos + strlen($marker);
        $meta = self::decodeMmdbData($raw, $metaOffset, $metaOffset);
        if (!is_array($meta) || !isset($meta['node_count'], $meta['record_size'])) {
            return null;
        }
        $nodeCount = (int) $meta['node_count'];
        $recordSize = (int) $meta['record_size'];
        $ipVersion = (int) ($meta['ip_version'] ?? 6);
        if (!in_array($recordSize, [24, 28, 32], true) || $nodeCount <= 0) {
            return null;
        }
        $treeSize = (int) (($recordSize * 2 / 8) * $nodeCount);
        $reader = [
            'raw' => $raw,
            'node_count' => $nodeCount,
            'record_size' => $recordSize,
            'ip_version' => $ipVersion,
            'tree_size' => $treeSize,
            'data_base' => $treeSize + 16,
        ];
        self::$mmdbCache[$cacheKey] = $reader;
        return $reader;
    }

    /**
     * @param array{raw: string, node_count: int, record_size: int, ip_version: int, tree_size: int, data_base: int} $reader
     * @return array<string, mixed>|null
     */
    private static function builtinMmdbGet(array $reader, string $ip): ?array
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        $bitsTotal = strlen($packed) * 8; // 32 for IPv4, 128 for IPv6
        $raw = $reader['raw'];
        $nodeCount = $reader['node_count'];
        $recordSize = $reader['record_size'];
        $dataBase = $reader['data_base'];
        $byteSize = (int) ($recordSize * 2 / 8);

        $node = 0;
        $bitIndex = 0;

        // If DB is IPv6 and IP is IPv4, walk 96 zero bits first (MaxMind standard)
        if ($reader['ip_version'] === 6 && $bitsTotal === 32) {
            for ($i = 0; $i < 96; $i++) {
                if ($node >= $nodeCount) {
                    break;
                }
                $node = self::readMmdbNode($raw, $node, 0, $recordSize, $byteSize);
            }
        }

        for ($bit = 0; $bit < $bitsTotal && $node < $nodeCount; $bit++) {
            $byteVal = ord($packed[$bit >> 3]);
            $dir = ($byteVal >> (7 - ($bit & 7))) & 1;
            $node = self::readMmdbNode($raw, $node, $dir, $recordSize, $byteSize);
            $bitIndex++;
        }

        if ($node <= $nodeCount) {
            return null;
        }
        $offset = ($node - $nodeCount) + $reader['tree_size'];
        $decoded = self::decodeMmdbData($raw, $offset, $dataBase);
        return is_array($decoded) ? $decoded : null;
    }

    private static function readMmdbNode(string $raw, int $node, int $dir, int $recordSize, int $byteSize): int
    {
        $off = $node * $byteSize;
        if ($recordSize === 24) {
            $b0 = ord($raw[$off]);
            $b1 = ord($raw[$off + 1]);
            $b2 = ord($raw[$off + 2]);
            return $dir === 0 ? (($b0 << 16) | ($b1 << 8) | $b2) : (($b2 << 16) | ($b1 << 8) | ord($raw[$off + 3]));
        }
        if ($recordSize === 28) {
            $b0 = ord($raw[$off]);
            $b1 = ord($raw[$off + 1]);
            $b2 = ord($raw[$off + 2]);
            $b3 = ord($raw[$off + 3]);
            $mid = ord($raw[$off + 4]);
            return $dir === 0
                ? (((($mid & 0xF0) << 20) | ($b0 << 16) | ($b1 << 8) | $b2))
                : (((($mid & 0x0F) << 24) | ($b2 << 16) | ($b3 << 8) | ord($raw[$off + 5])));
        }
        // 32-bit record size
        $slice = substr($raw, $off + ($dir * 4), 4);
        $unpacked = unpack('N', $slice);
        return (int) ($unpacked[1] ?? 0);
    }

    /**
     * Decode MaxMind DB data section value starting at $offset.
     * @return mixed
     */
    private static function decodeMmdbData(string $raw, int $offset, int $dataBase, int $depth = 0)
    {
        if ($depth > 24 || $offset >= strlen($raw)) {
            return null;
        }
        $ctrl = ord($raw[$offset]);
        $offset++;

        $type = $ctrl >> 5;
        if ($type === 0) {
            $type = ord($raw[$offset]) + 7;
            $offset++;
        }

        $size = $ctrl & 0x1F;
        if ($size === 29) {
            $size = 29 + ord($raw[$offset]);
            $offset++;
        } elseif ($size === 30) {
            $size = 285 + ((ord($raw[$offset]) << 8) | ord($raw[$offset + 1]));
            $offset += 2;
        } elseif ($size === 31) {
            $size = 65821 + ((ord($raw[$offset]) << 16) | (ord($raw[$offset + 1]) << 8) | ord($raw[$offset + 2]));
            $offset += 3;
        }

        // Type 1: pointer
        if ($type === 1) {
            $ptrSize = (($ctrl >> 3) & 0x3) + 1;
            $base = $type; // unused
            $v = 0;
            for ($i = 0; $i < $ptrSize; $i++) {
                $v = ($v << 8) | ord($raw[$offset + $i]);
            }
            $offset += $ptrSize;
            $ptrVal = $v + ($ptrSize === 1 ? 0 : ($ptrSize === 2 ? 2048 : ($ptrSize === 3 ? 526336 : 0)));
            return self::decodeMmdbData($raw, $dataBase + $ptrVal, $dataBase, $depth + 1);
        }

        // Type 2: UTF-8 string
        if ($type === 2) {
            return substr($raw, $offset, $size);
        }
        // Type 3: double
        if ($type === 3) {
            $u = unpack('E', substr($raw, $offset, 8));
            return $u[1] ?? 0.0;
        }
        // Type 4: bytes
        if ($type === 4) {
            return substr($raw, $offset, $size);
        }
        // Type 5, 6, 9, 10: uint16/uint32/uint64/uint128
        if (in_array($type, [5, 6, 9, 10], true)) {
            $v = 0;
            for ($i = 0; $i < $size; $i++) {
                $v = ($v << 8) | ord($raw[$offset + $i]);
            }
            return $v;
        }
        // Type 7: map
        if ($type === 7) {
            $map = [];
            $cur = $offset;
            for ($i = 0; $i < $size; $i++) {
                $kRes = self::decodeMmdbItemWithPos($raw, $cur, $dataBase, $depth + 1);
                $cur = $kRes[1];
                $vRes = self::decodeMmdbItemWithPos($raw, $cur, $dataBase, $depth + 1);
                $cur = $vRes[1];
                $map[(string) $kRes[0]] = $vRes[0];
            }
            return $map;
        }
        // Type 8: int32
        if ($type === 8) {
            $v = 0;
            for ($i = 0; $i < $size; $i++) {
                $v = ($v << 8) | ord($raw[$offset + $i]);
            }
            return $v;
        }
        // Type 11: array
        if ($type === 11) {
            $arr = [];
            $cur = $offset;
            for ($i = 0; $i < $size; $i++) {
                $vRes = self::decodeMmdbItemWithPos($raw, $cur, $dataBase, $depth + 1);
                $cur = $vRes[1];
                $arr[] = $vRes[0];
            }
            return $arr;
        }
        // Type 14: boolean
        if ($type === 14) {
            return $size !== 0;
        }
        // Type 15: float
        if ($type === 15) {
            $u = unpack('G', substr($raw, $offset, 4));
            return $u[1] ?? 0.0;
        }

        return null;
    }

    /**
     * @return array{0: mixed, 1: int}
     */
    private static function decodeMmdbItemWithPos(string $raw, int $offset, int $dataBase, int $depth): array
    {
        $ctrl = ord($raw[$offset]);
        $offset++;
        $type = $ctrl >> 5;
        if ($type === 0) {
            $type = ord($raw[$offset]) + 7;
            $offset++;
        }
        $size = $ctrl & 0x1F;
        if ($size === 29) {
            $size = 29 + ord($raw[$offset]);
            $offset++;
        } elseif ($size === 30) {
            $size = 285 + ((ord($raw[$offset]) << 8) | ord($raw[$offset + 1]));
            $offset += 2;
        } elseif ($size === 31) {
            $size = 65821 + ((ord($raw[$offset]) << 16) | (ord($raw[$offset + 1]) << 8) | ord($raw[$offset + 2]));
            $offset += 3;
        }

        if ($type === 1) {
            $ptrSize = (($ctrl >> 3) & 0x3) + 1;
            $v = 0;
            for ($i = 0; $i < $ptrSize; $i++) {
                $v = ($v << 8) | ord($raw[$offset + $i]);
            }
            $offset += $ptrSize;
            $ptrVal = $v + ($ptrSize === 1 ? 0 : ($ptrSize === 2 ? 2048 : ($ptrSize === 3 ? 526336 : 0)));
            return [self::decodeMmdbData($raw, $dataBase + $ptrVal, $dataBase, $depth + 1), $offset];
        }
        if ($type === 7) {
            $map = [];
            for ($i = 0; $i < $size; $i++) {
                $k = self::decodeMmdbItemWithPos($raw, $offset, $dataBase, $depth + 1);
                $offset = $k[1];
                $v = self::decodeMmdbItemWithPos($raw, $offset, $dataBase, $depth + 1);
                $offset = $v[1];
                $map[(string) $k[0]] = $v[0];
            }
            return [$map, $offset];
        }
        if ($type === 11) {
            $arr = [];
            for ($i = 0; $i < $size; $i++) {
                $v = self::decodeMmdbItemWithPos($raw, $offset, $dataBase, $depth + 1);
                $offset = $v[1];
                $arr[] = $v[0];
            }
            return [$arr, $offset];
        }

        $val = self::decodeMmdbData($raw, $offset - 1, $dataBase, $depth);
        // Advance offset past scalar payload (string, bytes, ints, float, double, bool)
        $skip = $offset;
        if (in_array($type, [2, 4, 5, 6, 8, 9, 10], true)) {
            $skip += $size;
        } elseif ($type === 3) {
            $skip += 8;
        } elseif ($type === 15) {
            $skip += 4;
        }
        return [$val, $skip];
    }

    /**
     * @param array<string, mixed> $server
     * @param list<string> $keys
     */
    private static function firstHeader(array $server, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (!empty($server[$k]) && is_scalar($server[$k])) {
                $v = trim((string) $server[$k]);
                if ($v !== '') {
                    return $v;
                }
            }
        }
        return null;
    }

    private static function sanitizeCountry(string $cc): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z]/', '', trim($cc)) ?? '');
        if (strlen($clean) === 2 && $clean !== 'T1') {
            return $clean;
        }
        return 'XX';
    }

    private static function sanitizeCity(string $city): string
    {
        $clean = trim(preg_replace('/[\\x00-\\x1F\\x7F]/', '', $city) ?? '');
        if ($clean === '') {
            return 'Unknown';
        }
        return mb_substr($clean, 0, 96);
    }
}
