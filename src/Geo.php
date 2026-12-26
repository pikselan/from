<?php
declare(strict_types=1);

namespace From;

/**
 * GeoIP privacy-first: MaxMind GeoLite2 .mmdb lokal (pure-PHP streaming,
 * kompatibel format MMDB v2, PHP 7.3+, hemat memori di cPanel), dengan
 * fallback header CDN yang disanitasi. IP mentah tidak pernah disimpan.
 */
final class Geo
{
    private static $handle = null;
    private static $meta = null; // ['path','node_count','record_size','ip_version','search_tree_size','pointer_base','ip_v4_start']

    public static function lookup(string $ip): array
    {
        $result = ['country_code' => null, 'city' => null];
        $mmdb = from_config()['geoip_mmdb'] ?? '';
        if ($mmdb && is_file($mmdb) && is_readable($mmdb)) {
            try {
                $data = self::mmdbLookup($mmdb, $ip);
                if (is_array($data)) {
                    $cc = isset($data['country']['iso_code']) && is_string($data['country']['iso_code'])
                        ? strtoupper($data['country']['iso_code']) : null;
                    if ($cc && preg_match('/^[A-Z]{2}$/', $cc) && $cc !== 'XX') {
                        $result['country_code'] = $cc;
                    }
                    $city = $data['city']['names']['en'] ?? ($data['city']['names']['id'] ?? null);
                    if (is_string($city)) {
                        $city = trim(preg_replace('/[^\p{L}\p{N} .\-\']/u', '', strip_tags($city)));
                        $result['city'] = mb_substr($city, 0, 80) ?: null;
                    }
                }
            } catch (\Throwable $e) {
                from_log('GeoIP mmdb error: ' . $e->getMessage(), 'warning');
            }
        }
        if (!$result['country_code']) {
            foreach (['HTTP_CF_IPCOUNTRY', 'HTTP_X_GEO_COUNTRY', 'HTTP_X_COUNTRY_CODE', 'HTTP_X_VERIFY_COUNTRY'] as $h) {
                if (!empty($_SERVER[$h])) {
                    $cc = strtoupper(trim((string) $_SERVER[$h]));
                    if (preg_match('/^[A-Z]{2}$/', $cc) && $cc !== 'XX' && $cc !== 'T1') {
                        $result['country_code'] = $cc;
                        break;
                    }
                }
            }
        }
        if (!$result['city']) {
            foreach (['HTTP_CF_IPCITY', 'HTTP_X_GEO_CITY', 'HTTP_X_CITY'] as $h) {
                if (!empty($_SERVER[$h])) {
                    $city = trim(preg_replace('/[^\p{L}\p{N} .\-\']/u', '', strip_tags((string) $_SERVER[$h])));
                    if ($city !== '') {
                        $result['city'] = mb_substr($city, 0, 80);
                        break;
                    }
                }
            }
        }
        return $result;
    }

    private static function read($h, int $offset, int $len): string
    {
        if ($len === 0) {
            return '';
        }
        if ($offset < 0 || fseek($h, $offset) !== 0) {
            throw new \RuntimeException('Offset .mmdb di luar batas file.');
        }
        $out = fread($h, $len);
        if ($out === false || strlen($out) !== $len) {
            throw new \RuntimeException('Pembacaan .mmdb tidak lengkap.');
        }
        return $out;
    }

    private static function open(string $path): void
    {
        if (self::$meta && self::$meta['path'] === $path && is_resource(self::$handle)) {
            return;
        }
        if (is_resource(self::$handle)) {
            fclose(self::$handle);
            self::$handle = null;
        }
        $h = @fopen($path, 'rb');
        if (!$h) {
            throw new \RuntimeException('Tidak dapat membuka file .mmdb');
        }
        fseek($h, 0, SEEK_END);
        $size = ftell($h);
        $marker = "\xab\xcd\xefMaxMind.com";
        $search = $size;
        $meta = null;
        while ($search > 0) {
            $start = max(0, $search - 65536);
            $buf = self::read($h, $start, $search - $start);
            $pos = strrpos($buf, $marker);
            if ($pos !== false) {
                $metaOffset = $start + $pos + strlen($marker);
                $meta = self::decodeValue($h, $metaOffset, 0, true, 0)[0];
                break;
            }
            $search = $start;
        }
        if (!is_array($meta) || empty($meta['node_count']) || empty($meta['record_size'])) {
            fclose($h);
            throw new \RuntimeException('Metadata .mmdb tidak valid');
        }
        // Setiap node berisi 2 record -> nodeByteSize = record_size / 4 byte
        $treeSize = (int) $meta['node_count'] * intdiv((int) $meta['record_size'], 4);
        $meta['path'] = $path;
        $meta['search_tree_size'] = $treeSize;
        $meta['pointer_base'] = $treeSize + 16; // 16-byte data section separator
        self::$handle = $h;
        self::$meta = $meta;
    }

    private static function readNode(int $node, int $index): int
    {
        $m = self::$meta;
        $rs = (int) $m['record_size'];
        // Setiap node menempati recordSize/4 byte (24→6, 28→7, 32→8)
        $base = $node * intdiv($rs, 4);
        $h = self::$handle;
        if ($rs === 24) {
            $b = self::read($h, $base + $index * 3, 3);
            return unpack('N', "\x00" . $b)[1];
        }
        if ($rs === 28) {
            $b = self::read($h, $base + $index * 3, 4);
            $middle = $index === 0 ? (0xF0 & ord($b[3])) >> 4 : (0x0F & ord($b[0]));
            return unpack('N', chr($middle) . substr($b, $index, 3))[1];
        }
        if ($rs === 32) {
            $b = self::read($h, $base + $index * 4, 4);
            return unpack('N', $b)[1];
        }
        throw new \RuntimeException('record_size .mmdb tidak didukung: ' . $rs);
    }

    private static function mmdbLookup(string $path, string $ip)
    {
        self::open($path);
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        $m = self::$meta;
        $ipVersion = (int) ($m['ip_version'] ?? 6);
        $bitCount = strlen($packed) * 8;
        if ($ipVersion === 4 && $bitCount === 128) {
            return null;
        }
        $bytes = array_values(unpack('C*', $packed));
        $nodeCount = (int) $m['node_count'];
        $node = 0;

        // IPv4 pada tree IPv6: lewati 96 bit pertama sekali, lalu telusuri 32 bit IPv4
        if ($ipVersion === 6 && $bitCount === 32) {
            for ($i = 0; $i < 96 && $node < $nodeCount; $i++) {
                $node = self::readNode($node, 0);
            }
        }
        for ($i = 0; $i < $bitCount && $node < $nodeCount; $i++) {
            $bit = 1 & ($bytes[$i >> 3] >> (7 - ($i % 8)));
            $node = self::readNode($node, $bit);
        }
        if ($node === $nodeCount || $node > $nodeCount) {
            $dataOffset = ($node > $nodeCount)
                ? (int) $m['pointer_base'] + ($node - $nodeCount - 16)
                : 0;
            if ($dataOffset <= 0) {
                return null;
            }
            return self::decodeValue(self::$handle, $dataOffset, 0, true, (int) self::$meta['pointer_base'])[0];
        }
        return null;
    }

    /**
     * De kode satu nilai MMDB pada offset absolut; mengembalikan [nilai, offsetBerikutnya].
     * pointerBase = searchTreeSize + 16 (16-byte data section separator).
     */
    private static function decodeValue($h, int $offset, int $depth, bool $allowPointer, int $pointerBase): array
    {
        if ($depth > 64) {
            throw new \RuntimeException('Kedalaman pointer .mmdb berlebih');
        }
        $ctrl = ord(self::read($h, $offset, 1));
        $offset++;
        $type = $ctrl >> 5;

        if ($type === 1) { // POINTER
            if (!$allowPointer) {
                throw new \RuntimeException('Pointer bertingkat pada .mmdb');
            }
            $ps = (($ctrl >> 3) & 0x3) + 1;
            $buf = self::read($h, $offset, $ps);
            $offset += $ps; // offset berikutnya = tepat setelah byte pointer
            $base = $pointerBase;
            if ($ps === 1) {
                $ptr = unpack('n', chr($ctrl & 0x7) . $buf)[1] + $base;
            } elseif ($ps === 2) {
                $ptr = unpack('N', "\x00" . chr($ctrl & 0x7) . $buf)[1] + $base + 2048;
            } elseif ($ps === 3) {
                $ptr = unpack('N', chr($ctrl & 0x7) . $buf)[1] + $base + 526336;
            } else {
                $ptr = unpack('N', $buf)[1] + $base;
            }
            $resolved = self::decodeValue($h, $ptr, $depth + 1, false, $pointerBase);
            return [$resolved[0], $offset];
        }
        if ($type === 0) {
            $type = ord(self::read($h, $offset, 1)) + 7;
            $offset++;
        }
        $size = $ctrl & 31;
        if ($size >= 29) {
            $n = $size - 28;
            $b = self::read($h, $offset, $n);
            $offset += $n;
            $adj = 0;
            for ($i = 0; $i < $n; $i++) {
                $adj = ($adj << 8) + ord($b[$i]);
            }
            $size = $adj + [29 => 0, 1 => 29, 2 => 285, 3 => 65821][$n];
        }
        if ($size > 1048576) {
            throw new \RuntimeException('Ukuran nilai .mmdb melebihi batas');
        }

        switch ($type) {
            case 2:  // utf8_string
            case 4:  // bytes
                return [self::read($h, $offset, $size), $offset + $size];
            case 7:  // map
                $out = [];
                for ($i = 0; $i < $size; $i++) {
                    $k = self::decodeValue($h, $offset, $depth + 1, true, $pointerBase);
                    $offset = $k[1];
                    $v = self::decodeValue($h, $offset, $depth + 1, true, $pointerBase);
                    $offset = $v[1];
                    if (is_string($k[0])) {
                        $out[$k[0]] = $v[0];
                    }
                }
                return [$out, $offset];
            case 11: // array
                $out = [];
                for ($i = 0; $i < $size; $i++) {
                    $v = self::decodeValue($h, $offset, $depth + 1, true, $pointerBase);
                    $offset = $v[1];
                    $out[] = $v[0];
                }
                return [$out, $offset];
            case 14: // boolean
                return [$size !== 0, $offset];
            default:
                // Skalar fixed-width (dibutuhkan metadata: uint16/uint32/ip_version, dll.)
                $bytes = $size > 0 ? self::read($h, $offset, $size) : '';
                $newOffset = $offset + $size;
                if ($type === 3 && $size === 8) {
                    $u = unpack('E', $bytes);
                    return [$u ? $u[1] : null, $newOffset];
                }
                if ($type === 15 && $size === 4) {
                    $u = unpack('G', $bytes);
                    return [$u ? $u[1] : null, $newOffset];
                }
                if (in_array($type, [5, 6, 8, 9], true)) {
                    $v = 0;
                    for ($i = 0; $i < $size; $i++) {
                        $v = ($v << 8) + ord($bytes[$i]);
                    }
                    if ($type === 8 && $size < 4) {
                        $sign = 1 << (8 * $size - 1);
                        if ($v & $sign) $v -= (1 << (8 * $size));
                    }
                    return [$v, $newOffset];
                }
                return [null, $newOffset];
        }
    }
}
