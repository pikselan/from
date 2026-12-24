<?php
declare(strict_types=1);

namespace From;

/** SEO Diagnostic Lite + Security Header & TLS Hygiene (probe guard ketat). */
final class Probes
{
    public static function runSeo(array $site): array
    {
        $sid = (int) $site['id'];
        $url = 'https://' . $site['domain'] . '/';
        $res = Security::httpProbe($url);
        $html = $res['status'] >= 200 && $res['status'] < 400 ? $res['body'] : '';
        $dom = new \DOMDocument();
        $title = '';
        $metaDesc = '';
        $canonical = '';
        $robotsMeta = '';
        $og = ['title' => false, 'description' => false, 'image' => false];
        $h1 = 0;

        if ($html !== '') {
            $prev = libxml_use_internal_errors(true);
            @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);

            $t = $dom->getElementsByTagName('title');
            if ($t->length) $title = trim($t->item(0)->textContent);
            foreach ($dom->getElementsByTagName('meta') as $m) {
                $name = strtolower(trim($m->getAttribute('name')));
                $prop = strtolower(trim($m->getAttribute('property')));
                $content = trim($m->getAttribute('content'));
                if ($name === 'description') $metaDesc = $content;
                if ($name === 'robots') $robotsMeta = strtolower($content);
                if ($prop === 'og:title') $og['title'] = $content !== '';
                if ($prop === 'og:description') $og['description'] = $content !== '';
                if ($prop === 'og:image') $og['image'] = $content !== '';
            }
            foreach ($dom->getElementsByTagName('link') as $l) {
                if (strtolower(trim($l->getAttribute('rel'))) === 'canonical' && trim($l->getAttribute('href')) !== '') {
                    $canonical = trim($l->getAttribute('href'));
                }
            }
            $h1 = $dom->getElementsByTagName('h1')->length;
        }

        $robots = Security::httpProbe('https://' . $site['domain'] . '/robots.txt');
        $robotsOk = $robots['status'] === 200 && stripos($robots['body'], 'user-agent') !== false;
        $sitemap = Security::httpProbe('https://' . $site['domain'] . '/sitemap.xml');
        $sitemapOk = $sitemap['status'] === 200
            && (stripos($sitemap['body'], '<urlset') !== false || stripos($sitemap['body'], '<sitemapindex') !== false);

        $issues = [];
        $add = function (string $sev, string $code, string $msg, string $rec) use (&$issues): void {
            $issues[] = ['severity' => $sev, 'code' => $code, 'message' => $msg, 'recommendation' => $rec];
        };
        if ($res['status'] === 0) {
            $add('error', 'unreachable', 'Situs tidak dapat dijangkau via HTTPS: ' . (string) $res['error'],
                'Periksa DNS, SSL, dan konfigurasi hosting domain.');
        } elseif ($res['status'] >= 400) {
            $add('error', 'http_error', 'Halaman utama mengembalikan HTTP ' . $res['status'],
                'Pastikan halaman beranda mengembalikan HTTP 200.');
        }
        $tLen = mb_strlen($title);
        if ($tLen === 0) $add('error', 'title_missing', 'Tag <title> tidak ditemukan.', 'Tambahkan <title> unik 30–60 karakter.');
        elseif ($tLen < 30 || $tLen > 65) $add('warn', 'title_length', "Panjang title {$tLen} karakter (ideal 30–60).", 'Sesuaikan panjang <title> agar ringkas dan informatif.');
        $dLen = mb_strlen($metaDesc);
        if ($dLen === 0) $add('error', 'meta_desc_missing', 'Meta description tidak ditemukan.', 'Tambahkan meta description 120–160 karakter.');
        elseif ($dLen < 110 || $dLen > 165) $add('warn', 'meta_desc_length', "Panjang meta description {$dLen} karakter (ideal 120–160).", 'Ringkas atau lengkapi meta description.');
        if (!$canonical) $add('warn', 'canonical_missing', 'Link canonical tidak ditemukan.', 'Tambahkan <link rel="canonical"> dengan URL absolut HTTPS.');
        if (strpos($robotsMeta, 'noindex') !== false) $add('error', 'noindex', 'Halaman beranda memiliki directive noindex.', 'Hapus noindex bila halaman ini ingin terindeks.');
        foreach ($og as $k => $ok) {
            if (!$ok) $add('info', 'og_' . $k, "Open Graph og:{$k} belum ada.", "Tambahkan meta property=\"og:{$k}\" untuk pratinjau sosial.");
        }
        if ($h1 === 0) $add('error', 'h1_missing', 'Tidak ada tag <h1>.', 'Gunakan tepat satu <h1> sebagai judul utama halaman.');
        elseif ($h1 > 1) $add('warn', 'h1_multiple', "Ditemukan {$h1} tag <h1>.", 'Idealnya satu <h1> per halaman.');
        if (!$robotsOk) $add('warn', 'robots_txt', '/robots.txt tidak valid atau tidak ditemukan.', 'Sediakan /robots.txt dengan minimal directive User-agent.');
        if (!$sitemapOk) $add('warn', 'sitemap_xml', '/sitemap.xml tidak valid atau tidak ditemukan.', 'Sediakan XML sitemap dan daftarkan di Search Console.');

        // 404/traffic hygiene dari data kunjungan (30 hari terakhir)
        $nf = Analytics::notFoundPaths([$sid], gmdate('Y-m-d', strtotime('-29 days')), gmdate('Y-m-d'), 5);
        $nfTotal = 0;
        foreach ($nf as $n) $nfTotal += (int) $n['hits'];
        if ($nfTotal > 0) {
            $add('info', 'traffic_404', "Ada {$nfTotal} kunjungan ke URL 404/410 dalam 30 hari terakhir.",
                'Periksa tautan rusak atau tambahkan redirect 301 untuk path yang berpindah.');
        }

        Database::insert('seo_audits', [
            'site_id'       => $sid,
            'target_url'    => substr($url, 0, 500),
            'status_code'   => $res['status'] ?: null,
            'title_len'     => min(65535, $tLen),
            'meta_desc_len' => min(65535, $dLen),
            'h1_count'      => min(65535, $h1),
            'has_canonical' => $canonical ? 1 : 0,
            'robots_txt_ok' => $robotsOk ? 1 : 0,
            'sitemap_ok'    => $sitemapOk ? 1 : 0,
            'issues_json'   => json_encode($issues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        return ['status_code' => $res['status'], 'issues' => count($issues), 'robots_txt_ok' => $robotsOk, 'sitemap_ok' => $sitemapOk];
    }

    public static function runSecurity(array $site): array
    {
        $sid = (int) $site['id'];
        $domain = (string) $site['domain'];
        $httpsRes = Security::httpProbe('https://' . $domain . '/', 'GET', [], ['total_timeout' => 6]);
        $h = array_change_key_case($httpsRes['headers'], CASE_LOWER);
        $httpRes = Security::httpProbe('http://' . $domain . '/', 'GET', [], ['total_timeout' => 5, 'max_redirects' => 0]);
        $loc = strtolower((string) ($httpRes['headers']['location'] ?? ''));
        $httpsRedirect = in_array($httpRes['status'], [301, 302, 307, 308], true) && strpos($loc, 'https://') === 0 ? 1 : 0;

        $sslExpires = self::tlsExpiry($domain);
        $sslDays = $sslExpires ? (int) ceil((strtotime($sslExpires . ' 23:59:59 UTC') - time()) / 86400) : -1;

        $score = 0;
        $issues = [];
        $add = function (string $sev, string $code, string $msg, string $rec) use (&$issues): void {
            $issues[] = ['severity' => $sev, 'code' => $code, 'message' => $msg, 'recommendation' => $rec];
        };

        $hsts = (string) ($h['strict-transport-security'] ?? '');
        if (preg_match('/max-age\s*=\s*(\d+)/i', $hsts, $m) && (int) $m[1] >= 31536000) {
            $score += 20;
        } elseif ($hsts !== '') {
            $score += 10;
            $add('warn', 'hsts_short', 'HSTS aktif namun max-age < 1 tahun.', 'Gunakan Strict-Transport-Security: max-age=31536000; includeSubDomains.');
        } else {
            $add('error', 'hsts_missing', 'Header HSTS tidak ada.', 'Aktifkan HSTS di .htaccess / SSL cPanel: max-age=31536000.');
        }
        $csp = (string) ($h['content-security-policy'] ?? '');
        if ($csp !== '') {
            $score += stripos($csp, 'unsafe-eval') !== false ? 10 : 20;
            if (stripos($csp, 'unsafe-eval') !== false) {
                $add('warn', 'csp_unsafe', 'CSP mengandung unsafe-eval.', 'Hapus unsafe-eval dan gunakan nonce/hash.');
            }
        } else {
            $add('error', 'csp_missing', 'Header Content-Security-Policy tidak ada.', 'Tambahkan CSP minimal: default-src \'self\'; object-src \'none\'; frame-ancestors \'none\'.');
        }
        $xfo = (string) ($h['x-frame-options'] ?? '');
        if ($xfo !== '' || stripos($csp, 'frame-ancestors') !== false) $score += 15;
        else $add('warn', 'xfo_missing', 'X-Frame-Options / CSP frame-ancestors tidak ada.', 'Tambahkan X-Frame-Options: DENY atau SAMEORIGIN.');
        $xcto = strtolower((string) ($h['x-content-type-options'] ?? ''));
        if (strpos($xcto, 'nosniff') !== false) $score += 15;
        else $add('warn', 'xcto_missing', 'X-Content-Type-Options: nosniff tidak ada.', 'Tambahkan X-Content-Type-Options: nosniff untuk mencegah MIME sniffing.');
        if (!empty($h['referrer-policy'])) $score += 10;
        else $add('info', 'referrer_policy', 'Referrer-Policy tidak diatur.', 'Gunakan Referrer-Policy: strict-origin-when-cross-origin.');
        if (!empty($h['permissions-policy'])) $score += 5;
        else $add('info', 'permissions_policy', 'Permissions-Policy tidak diatur.', 'Batasi fitur browser: Permissions-Policy: geolocation=(), camera=(), microphone=().');
        if ($httpsRedirect) $score += 10;
        else $add('error', 'https_redirect', 'HTTP tidak mengredirect ke HTTPS.', 'Tambahkan redirect 301 HTTP→HTTPS di .htaccess cPanel.');
        if ($sslDays > 30) $score += 5;
        elseif ($sslDays >= 0) $add('warn', 'ssl_expiring', "Sertifikat TLS berakhir dalam {$sslDays} hari.", 'Perpanjang sertifikat SSL (AutoSSL cPanel) segera.');
        else $add('error', 'ssl_missing', 'Sertifikat TLS tidak dapat diverifikasi.', 'Pasang sertifikat SSL valid untuk domain.');

        if ($sslDays >= 0 && $sslDays <= 30) {
            $grade = 'D';
        } else {
            $grade = $score >= 85 ? 'A' : ($score >= 70 ? 'B' : ($score >= 55 ? 'C' : ($score >= 40 ? 'D' : 'F')));
        }
        if ($httpsRes['status'] === 0) {
            $grade = 'F';
            $add('error', 'tls_unreachable', 'Gagal menghubungi situs via HTTPS: ' . (string) $httpsRes['error'], 'Periksa SSL & firewall hosting.');
        }

        $headersOut = [];
        foreach (['strict-transport-security', 'content-security-policy', 'x-frame-options',
                  'x-content-type-options', 'referrer-policy', 'permissions-policy'] as $key) {
            $headersOut[$key] = substr((string) ($h[$key] ?? ''), 0, 500);
        }
        Database::insert('security_audits', [
            'site_id'        => $sid,
            'score'          => min(100, max(0, $score)),
            'grade'          => $grade,
            'https_redirect' => $httpsRedirect,
            'ssl_expires_at' => $sslExpires,
            'headers_json'   => json_encode($headersOut, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'issues_json'    => json_encode($issues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        return ['score' => $score, 'grade' => $grade, 'ssl_expires_at' => $sslExpires, 'issues' => count($issues)];
    }

    /** Sisa umur sertifikat TLS (YYYY-MM-DD) lewat stream SSL, SSRF-guarded. */
    private static function tlsExpiry(string $domain): ?string
    {
        try {
            $v = Security::validateTargetUrl('https://' . $domain . '/');
            if ((int) $v['port'] !== 443) return null;
            $ctx = stream_context_create([
                'ssl' => [
                    'peer_name'         => $v['host'],
                    'verify_peer'       => true,
                    'verify_peer_name'  => true,
                    'allow_self_signed' => false,
                ],
            ]);
            $sock = @stream_socket_client(
                'ssl://' . $v['host'] . ':443',
                $errno, $errstr, 4, STREAM_CLIENT_CONNECT, $ctx
            );
            if (!$sock) return null;
            $meta = stream_get_meta_data($sock);
            fclose($sock);
            $cert = $meta['crypto']['peer_cert'] ?? null;
            if (!is_array($cert) || empty($cert['validTo_time_t'])) return null;
            return gmdate('Y-m-d', (int) $cert['validTo_time_t']);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
