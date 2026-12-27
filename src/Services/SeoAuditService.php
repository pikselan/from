<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Database;
use From\Core\I18n;
use From\Core\SsrfGuard;

/**
 * SEO Diagnostic Lite Service (Section 2C).
 * Inspects title, meta description, canonical, robots/noindex, Open Graph, <h1>,
 * /robots.txt, /sitemap.xml, and 404 traffic impact — strictly SSRF-guarded (Invariant #3).
 */
final class SeoAuditService
{
    /**
     * Run SEO Diagnostic Lite for a site and store result in seo_audits.
     *
     * @param array<string, mixed> $site
     * @return array<string, mixed>
     */
    public static function auditSite(array $site, bool $allowPrivateForTests = false): array
    {
        $siteId = (int) $site['id'];
        $domain = (string) $site['domain'];
        $isLocalPort = str_contains($domain, ':');
        $baseUrl = $isLocalPort ? 'http://' . $domain : 'https://' . $domain;
        $targetUrl = $baseUrl . '/';

        $pageRes = SsrfGuard::safeHttpFetch($targetUrl, [
            'method' => 'GET',
            'timeout' => 10,
            'max_bytes' => 524288, // <= 1 MB hard cap
            'retries' => 1,
            'allow_private' => $allowPrivateForTests,
        ]);

        if (!empty($pageRes['ssrf_blocked'])
            || ($pageRes['error'] !== null && str_contains(strtolower((string) $pageRes['error']), 'ssrf'))) {
            throw new \InvalidArgumentException('Audit SEO ditolak oleh proteksi SSRF: ' . (string) $pageRes['error']);
        }

        $robotsRes = SsrfGuard::safeHttpFetch($baseUrl . '/robots.txt', [
            'method' => 'GET',
            'timeout' => 6,
            'max_bytes' => 131072,
            'max_redirects' => 2,
            'allow_private' => $allowPrivateForTests,
        ]);
        $robotsOk = $robotsRes['status_code'] >= 200 && $robotsRes['status_code'] < 300 && trim($robotsRes['body']) !== '';

        $sitemapRes = SsrfGuard::safeHttpFetch($baseUrl . '/sitemap.xml', [
            'method' => 'GET',
            'timeout' => 6,
            'max_bytes' => 262144,
            'max_redirects' => 2,
            'allow_private' => $allowPrivateForTests,
        ]);
        $sitemapOk = $sitemapRes['status_code'] >= 200 && $sitemapRes['status_code'] < 300
            && (str_contains(strtolower($sitemapRes['body']), '<urlset') || str_contains(strtolower($sitemapRes['body']), '<sitemapindex'));

        // Pull top 404 paths from analytics (last 30 days) to cross-reference SEO hygiene
        $cutoff = gmdate('Y-m-d', strtotime('-30 days'));
        $top404Rows = Database::fetchAll(
            "SELECT dim_value AS path, SUM(hits) AS hits
             FROM daily_dimension_stats
             WHERE site_id = ? AND dim_type = '404_path' AND stat_date >= ?
             GROUP BY dim_value ORDER BY hits DESC LIMIT 5",
            [$siteId, $cutoff]
        );
        $total404 = 0;
        foreach ($top404Rows as $r) {
            $total404 += (int) $r['hits'];
        }

        $parsed = self::analyzeHtml(
            $pageRes['body'],
            $pageRes['status_code'],
            $pageRes['headers'],
            $robotsOk,
            $robotsRes['body'],
            $sitemapOk,
            $pageRes['latency_ms'],
            $top404Rows
        );

        $now = Database::nowUtc();
        $metaJson = [
            'title' => $parsed['title'],
            'meta_description' => $parsed['meta_description'],
            'canonical' => $parsed['canonical'],
            'robots_meta' => $parsed['robots_meta'],
            'noindex' => $parsed['noindex'],
            'open_graph' => $parsed['open_graph'],
            'h1_texts' => $parsed['h1_texts'],
            'latency_ms' => $pageRes['latency_ms'],
            'top_404_paths' => $top404Rows,
            'error' => $pageRes['error'],
        ];

        Database::execute(
            'INSERT INTO seo_audits
                (site_id, target_url, status_code, title_len, meta_desc_len, h1_count, has_canonical, robots_txt_ok, sitemap_ok, score, issues_json, meta_json, checked_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $siteId,
                $targetUrl,
                $pageRes['status_code'],
                $parsed['title_len'],
                $parsed['meta_desc_len'],
                $parsed['h1_count'],
                $parsed['has_canonical'] ? 1 : 0,
                $robotsOk ? 1 : 0,
                $sitemapOk ? 1 : 0,
                $parsed['score'],
                json_encode($parsed['issues'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($metaJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $now,
            ]
        );

        return [
            'site_id' => $siteId,
            'target_url' => $targetUrl,
            'status_code' => $pageRes['status_code'],
            'score' => $parsed['score'],
            'title_len' => $parsed['title_len'],
            'meta_desc_len' => $parsed['meta_desc_len'],
            'h1_count' => $parsed['h1_count'],
            'has_canonical' => $parsed['has_canonical'],
            'robots_txt_ok' => $robotsOk,
            'sitemap_ok' => $sitemapOk,
            'issues' => $parsed['issues'],
            'meta' => $metaJson,
            'checked_at' => $now,
        ];
    }

    /**
     * Pure HTML & SEO signal analyzer (deterministic, testable).
     *
     * @param array<string, string> $headers
     * @param list<array{path: string, hits: int|string}> $top404Paths
     * @return array<string, mixed>
     */
    public static function analyzeHtml(
        string $html,
        int $statusCode,
        array $headers,
        bool $robotsTxtOk,
        string $robotsTxtBody,
        bool $sitemapOk,
        int $latencyMs,
        array $top404Paths = []
    ): array {
        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
            $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $titleLen = mb_strlen($title);

        $metaDesc = '';
        if (preg_match('/<meta[^>]+name\s*=\s*["\']description["\'][^>]+content\s*=\s*["\'](.*?)["\']/is', $html, $m)
            || preg_match('/<meta[^>]+content\s*=\s*["\'](.*?)["\'][^>]+name\s*=\s*["\']description["\']/is', $html, $m)) {
            $metaDesc = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $metaDescLen = mb_strlen($metaDesc);

        $canonical = '';
        if (preg_match('/<link[^>]+rel\s*=\s*["\']canonical["\'][^>]+href\s*=\s*["\'](.*?)["\']/is', $html, $m)
            || preg_match('/<link[^>]+href\s*=\s*["\'](.*?)["\'][^>]+rel\s*=\s*["\']canonical["\']/is', $html, $m)) {
            $canonical = trim($m[1]);
        }
        $hasCanonical = $canonical !== '';

        // Robots / noindex check (meta robots + X-Robots-Tag header)
        $robotsMeta = strtolower($headers['x-robots-tag'] ?? '');
        if (preg_match('/<meta[^>]+name\s*=\s*["\']robots["\'][^>]+content\s*=\s*["\'](.*?)["\']/is', $html, $m)) {
            $robotsMeta .= ' ' . strtolower(trim($m[1]));
        }
        $noindex = str_contains($robotsMeta, 'noindex');

        // Open Graph tags
        $og = ['title' => '', 'description' => '', 'image' => ''];
        foreach (['title', 'description', 'image'] as $prop) {
            if (preg_match('/<meta[^>]+property\s*=\s*["\']og:' . $prop . '["\'][^>]+content\s*=\s*["\'](.*?)["\']/is', $html, $m)
                || preg_match('/<meta[^>]+content\s*=\s*["\'](.*?)["\'][^>]+property\s*=\s*["\']og:' . $prop . '["\']/is', $html, $m)) {
                $og[$prop] = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }

        // <h1> tags
        $h1Texts = [];
        if (preg_match_all('/<h1[^>]*>(.*?)<\/h1>/is', $html, $matches)) {
            foreach ($matches[1] as $h) {
                $h1Texts[] = trim(html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        $h1Count = count($h1Texts);

        $score = 100;
        $issues = [];

        if ($statusCode < 200 || $statusCode >= 300) {
            $score -= 30;
            $issues[] = [
                'severity' => 'critical',
                'code' => 'HTTP_STATUS',
                'message' => I18n::t('Main page returned HTTP :code (ideal: 200).', ['code' => $statusCode]),
                'recommendation' => I18n::t('Make sure the main URL returns HTTP 200 OK.'),
            ];
        }

        if ($titleLen === 0) {
            $score -= 20;
            $issues[] = ['severity' => 'high', 'code' => 'TITLE_MISSING', 'message' => I18n::t('No <title> tag found.'), 'recommendation' => I18n::t('Add a unique <title> of 30–60 characters.')];
        } elseif ($titleLen < 25 || $titleLen > 70) {
            $score -= 8;
            $issues[] = ['severity' => 'medium', 'code' => 'TITLE_LENGTH', 'message' => I18n::t('<title> length (:n characters) is not ideal (30–65 recommended).', ['n' => $titleLen]), 'recommendation' => I18n::t('Keep the title short and include the main keywords.')];
        }

        if ($metaDescLen === 0) {
            $score -= 15;
            $issues[] = ['severity' => 'high', 'code' => 'META_DESC_MISSING', 'message' => I18n::t('Meta description not found.'), 'recommendation' => I18n::t('Add <meta name="description" content="..."> of 120–160 characters.')];
        } elseif ($metaDescLen < 70 || $metaDescLen > 180) {
            $score -= 5;
            $issues[] = ['severity' => 'low', 'code' => 'META_DESC_LENGTH', 'message' => I18n::t('Meta description length (:n characters) is not ideal (120–160 recommended).', ['n' => $metaDescLen]), 'recommendation' => I18n::t('Make the description informative in search results.')];
        }

        if (!$hasCanonical) {
            $score -= 10;
            $issues[] = ['severity' => 'medium', 'code' => 'CANONICAL_MISSING', 'message' => I18n::t('No rel="canonical" link found.'), 'recommendation' => I18n::t('Add <link rel="canonical" href="..."> to prevent duplicate URLs.')];
        }

        if ($noindex) {
            $score -= 25;
            $issues[] = ['severity' => 'critical', 'code' => 'NOINDEX_DETECTED', 'message' => I18n::t('A "noindex" directive blocks search engine indexing.'), 'recommendation' => I18n::t('Remove noindex on production pages that should appear in Google.')];
        }

        if ($h1Count === 0) {
            $score -= 10;
            $issues[] = ['severity' => 'medium', 'code' => 'H1_MISSING', 'message' => I18n::t('Main <h1> tag not found.'), 'recommendation' => I18n::t('Use exactly 1 <h1> tag describing the page topic.')];
        } elseif ($h1Count > 1) {
            $score -= 6;
            $issues[] = ['severity' => 'low', 'code' => 'H1_MULTIPLE', 'message' => I18n::t('Found :n <h1> tags on a single page.', ['n' => $h1Count]), 'recommendation' => I18n::t('Use a single main <h1> and an <h2>/<h3> hierarchy for subheadings.')];
        }

        if ($og['title'] === '' || $og['description'] === '') {
            $score -= 5;
            $issues[] = ['severity' => 'low', 'code' => 'OG_INCOMPLETE', 'message' => I18n::t('Open Graph tags (og:title / og:description) are incomplete.'), 'recommendation' => I18n::t('Add og:title, og:description, and og:image for social sharing.')];
        }

        if (!$robotsTxtOk) {
            $score -= 8;
            $issues[] = ['severity' => 'medium', 'code' => 'ROBOTS_TXT_MISSING', 'message' => I18n::t('/robots.txt could not be accessed.'), 'recommendation' => I18n::t('Provide /robots.txt with crawl rules and a Sitemap: directive.')];
        } elseif (!str_contains(strtolower($robotsTxtBody), 'sitemap:')) {
            $score -= 2;
            $issues[] = ['severity' => 'low', 'code' => 'ROBOTS_NO_SITEMAP', 'message' => I18n::t('/robots.txt found but it has no Sitemap: line.'), 'recommendation' => I18n::t('Add a Sitemap: https://yourdomain.com/sitemap.xml line in /robots.txt.')];
        }

        if (!$sitemapOk) {
            $score -= 10;
            $issues[] = ['severity' => 'medium', 'code' => 'SITEMAP_MISSING', 'message' => I18n::t('/sitemap.xml is missing or not valid XML.'), 'recommendation' => I18n::t('Create and publish /sitemap.xml to help search engines crawl the site.')];
        }

        if ($latencyMs > 2000) {
            $score -= 5;
            $issues[] = ['severity' => 'medium', 'code' => 'SLOW_RESPONSE', 'message' => I18n::t('Main page response is slow (:ms ms).', ['ms' => $latencyMs]), 'recommendation' => I18n::t('Enable page caching and keep TTFB under 800 ms.')];
        }

        if ($top404Paths !== []) {
            $topPath = (string) $top404Paths[0]['path'];
            $topHits = (int) $top404Paths[0]['hits'];
            $score -= 4;
            $issues[] = [
                'severity' => 'medium',
                'code' => 'TRAFFIC_404_HIGH',
                'message' => I18n::t('404 traffic detected on :path (:hits hits in 30 days).', ['path' => $topPath, 'hits' => $topHits]),
                'recommendation' => I18n::t('Add a 301 redirect from broken URLs to related pages or fix internal links.'),
            ];
        }

        return [
            'score' => max(0, min(100, $score)),
            'title' => $title,
            'title_len' => $titleLen,
            'meta_description' => $metaDesc,
            'meta_desc_len' => $metaDescLen,
            'canonical' => $canonical,
            'has_canonical' => $hasCanonical,
            'robots_meta' => trim($robotsMeta),
            'noindex' => $noindex,
            'open_graph' => $og,
            'h1_texts' => $h1Texts,
            'h1_count' => $h1Count,
            'issues' => $issues,
        ];
    }

    /**
     * Fetch recent SEO audit history for a site.
     * @return list<array<string, mixed>>
     */
    public static function getHistory(int $siteId, int $limit = 15): array
    {
        return Database::fetchAll(
            'SELECT id, target_url, status_code, title_len, meta_desc_len, h1_count, has_canonical, robots_txt_ok, sitemap_ok, score, issues_json, meta_json, checked_at
             FROM seo_audits WHERE site_id = ? ORDER BY checked_at DESC, id DESC LIMIT ?',
            [$siteId, max(1, min(50, $limit))]
        );
    }
}
