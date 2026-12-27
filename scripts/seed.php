<?php

declare(strict_types=1);

/**
 * From — Database Seeder (Creates rich demo multi-tenant workspace, domains, realistic
 * analytics raw_events & daily rollups, SEO/Security audits, uptime checks/incidents,
 * share link, payment_logs, and notifications for immediate interactive preview).
 *
 * Usage: php scripts/seed.php [--force]
 */

if (PHP_SAPI !== 'cli' && !defined('FROM_CLI_MODE')) {
    http_response_code(403);
    exit('CLI only.');
}

if (!defined('FROM_CLI_MODE')) {
    define('FROM_CLI_MODE', true);
}
require_once dirname(__DIR__) . '/src/bootstrap.php';

use From\Core\Config;
use From\Core\Database;
use From\Core\Security;
use From\Services\AuditLogger;
use From\Services\SubscriptionService;

Database::ensureInitialized();

$demoEmail = 'demo@from.app';
$now = Database::nowUtc();
$force = in_array('--force', $argv ?? [], true);

$existing = Database::fetchOne('SELECT id FROM users WHERE email = ?', [$demoEmail]);
if ($existing !== null && !$force) {
    echo "[INFO] Demo account already exists (id={$existing['id']}). Use --force to reset demo data.\n";
    exit(0);
}

if ($force) {
    Database::execute('DELETE FROM users WHERE email IN (?, ?, ?)', [$demoEmail, 'free@from.app', 'admin@from.app']);
}

// 1. Create Demo Tenant User (Premium plan so all features can be explored immediately, plus Free test user!)
$passwordHash = password_hash('DemoFrom2026!', defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
Database::execute(
    'INSERT INTO users (name, email, password_hash, plan_code, status, digest_frequency, self_excluded, is_admin, email_verified_at, created_at, updated_at)
     VALUES (?, ?, ?, \'premium\', \'active\', \'weekly\', 0, 0, ?, ?, ?)',
    ['Nadia Kusuma (Demo)', $demoEmail, $passwordHash, $now, $now, $now]
);
$demoUserId = Database::lastInsertId();
SubscriptionService::changePlan($demoUserId, 'premium', 'active');

// Record sample paid payment log for Premium
Database::execute(
    'INSERT INTO payment_logs (user_id, amount, plan_code, payment_method, reference_id, status, notes, verified_at, created_at)
     VALUES (?, 100000, \'premium\', \'qris_manual\', \'FROM-DEMO-202612-001\', \'paid\', \'Aktivasi paket Premium bulanan (demo)\', ?, ?)',
    [$demoUserId, $now, Database::dateAddUtc($now, '-18 days')]
);

// 2. Create 2 Demo Sites (1st registered to preview host so /demo snippet collects real events cleanly!)
$appHost = Security::normalizeDomain((string) parse_url((string) Config::get('app.url', 'http://127.0.0.1:8080'), PHP_URL_HOST) ?: '127.0.0.1');
$appPort = parse_url((string) Config::get('app.url', 'http://127.0.0.1:8080'), PHP_URL_PORT);
$previewDomain = ($appPort && !in_array((int) $appPort, [80, 443], true)) ? $appHost . ':' . $appPort : $appHost;
if ($previewDomain === '') {
    $previewDomain = 'localhost';
}

$key1 = Security::generateSiteKey();
$key2 = Security::generateSiteKey();

Database::execute(
    'INSERT INTO sites (user_id, name, site_key, domain, timezone, is_active, is_locked, uptime_enabled, uptime_url, uptime_fail_threshold, created_by, created_at, updated_at)
     VALUES (?, ?, ?, ?, \'Asia/Jakarta\', 1, 0, 1, ?, 3, ?, ?, ?)',
    [$demoUserId, 'From Demo Preview Site', $key1, $previewDomain, 'https://example.com/', $demoUserId, Database::dateAddUtc($now, '-40 days'), $now]
);
$site1Id = Database::lastInsertId();

Database::execute(
    'INSERT INTO sites (user_id, name, site_key, domain, timezone, is_active, is_locked, uptime_enabled, uptime_url, uptime_fail_threshold, created_by, created_at, updated_at)
     VALUES (?, ?, ?, ?, \'Asia/Jakarta\', 1, 0, 1, ?, 3, ?, ?, ?)',
    [$demoUserId, 'Toko Nusantara ID', $key2, 'tokonusantara.example.com', 'https://tokonusantara.example.com/', $demoUserId, Database::dateAddUtc($now, '-30 days'), $now]
);
$site2Id = Database::lastInsertId();

// 3. Seed 14 days of realistic analytics (raw_events + daily_site_stats + daily_dimension_stats)
$pages = ['/', '/harga', '/fitur', '/blog/privacy-first-analytics', '/blog/tls-hygiene-check', '/docs/snippet', '/kontak'];
$referrers = ['Direct', 'google.com', 'github.com', 'news.ycombinator.com', 'linkedin.com', 'twitter.com'];
$countries = [
    ['ID', 'Jakarta'],
    ['ID', 'Bandung'],
    ['ID', 'Surabaya'],
    ['SG', 'Singapore'],
    ['MY', 'Kuala Lumpur'],
    ['JP', 'Tokyo'],
    ['AU', 'Sydney'],
    ['US', 'San Francisco'],
];
$devices = ['desktop', 'mobile', 'mobile', 'desktop', 'tablet'];
$browsers = ['Chrome', 'Safari', 'Firefox', 'Edge'];
$oses = ['Windows', 'Android', 'iOS', 'macOS', 'Linux'];
$utmSources = [null, null, 'google', 'newsletter', 'twitter', 'producthunt'];
$utmMediums = [null, null, 'cpc', 'email', 'social', 'launch'];
$utmCampaigns = [null, null, 'akhir-tahun', 'rilis-awal', 'privasi-2026', 'launch-id'];

$insertRaw = Database::pdo()->prepare(
    'INSERT INTO raw_events (site_id, visitor_hash, session_id, event_type, event_name, path, referrer_domain, country_code, city, device_type, browser, os, search_engine, search_query, utm_source, utm_medium, utm_campaign, duration_sec, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);

$searchPhrases = [
    'analytics tanpa cookie', 'alternatif google analytics', 'privacy analytics self hosted',
    'cara pasang snippet tracking', 'web analytics murah indonesia', 'monitoring uptime website',
    'cek security header website', 'seo audit tool gratis', 'tracking tanpa gdpr',
];
$botHits = [];
$insertRawForSite = function (int $siteId, int $daysBack, int $eventsPerDay) use (
    $insertRaw, $pages, $referrers, $countries, $devices, $browsers, $oses, $utmSources, $utmMediums, $utmCampaigns, $searchPhrases
): void {
    $baseTs = time() - ($daysBack * 86400);
    for ($i = 0; $i < $eventsPerDay; $i++) {
        $offsetSec = random_int(0, 82000);
        $ts = $baseTs + $offsetSec;
        if ($ts > time()) {
            $ts = time() - random_int(10, 300);
        }
        $dtUtc = gmdate('Y-m-d H:i:s', $ts);
        $dateYmd = gmdate('Y-m-d', $ts);
        $visitorIp = '203.0.113.' . random_int(2, 240);
        $ua = 'Mozilla/5.0 DemoBrowser';
        $vHash = Security::dailyVisitorHash($visitorIp, $ua, $siteId, $dateYmd);
        $sid = 'sess_' . substr(hash('md5', $vHash . gmdate('H', $ts)), 0, 16);
        $page = $pages[array_rand($pages)];
        $ref = $referrers[array_rand($referrers)];
        $geo = $countries[array_rand($countries)];
        $dev = $devices[array_rand($devices)];
        $br = $browsers[array_rand($browsers)];
        $os = $oses[array_rand($oses)];
        $uIdx = array_rand($utmSources);
        $uSrc = $utmSources[$uIdx];
        $uMed = $utmMediums[$uIdx];
        $uCmp = $utmCampaigns[$uIdx];
        $dur = random_int(8, 165);
        // ~25% kunjungan datang dari mesin pencari (untuk laporan keyphrases/keywords)
        $searchEngine = null;
        $searchQuery = null;
        if (in_array($ref, ['google.com', 'google.co.id', 'bing.com', 'duckduckgo.com', 'yahoo.com'], true) && random_int(1, 100) <= 70) {
            $searchEngine = str_starts_with($ref, 'google') ? 'google' : explode('.', $ref)[0];
            $searchQuery = $searchPhrases[array_rand($searchPhrases)];
        }
        $insertRaw->execute([$siteId, $vHash, $sid, 'pageview', null, $page, $ref, $geo[0], $geo[1], $dev, $br, $os, $searchEngine, $searchQuery, $uSrc, $uMed, $uCmp, $dur, $dtUtc]);
    }
};

for ($d = 13; $d >= 0; $d--) {
    $eventsToday = $d === 0 ? 22 : random_int(28, 56);
    $insertRawForSite($site1Id, $d, $eventsToday);
    $insertRawForSite($site2Id, $d, max(10, (int) round($eventsToday * 0.7)));
}

// Add a couple of 404 hygiene events & custom events for richness
for ($k = 0; $k < 4; $k++) {
    $ts = gmdate('Y-m-d H:i:s', time() - random_int(600, 14400));
    $vh = Security::dailyVisitorHash('198.51.100.' . ($k + 1), 'Mozilla/5.0', $site1Id, gmdate('Y-m-d'));
    $insertRaw->execute([$site1Id, $vh, 'sess_404_' . $k, '404', null, '/halaman-lama-404', 'google.com', 'ID', 'Jakarta', 'mobile', 'Chrome', 'Android', null, null, null, null, null, 0, $ts]);
}
$vhEv = Security::dailyVisitorHash('203.0.113.50', 'Mozilla/5.0', $site1Id, gmdate('Y-m-d'));
$insertRaw->execute([$site1Id, $vhEv, 'sess_ev_1', 'custom', 'signup_click', '/harga', 'Direct', 'ID', 'Jakarta', 'desktop', 'Chrome', 'Windows', null, null, 'google', 'cpc', 'akhir-tahun', 0, gmdate('Y-m-d H:i:s', time() - 1200)]);
$insertRaw->execute([$site1Id, $vhEv, 'sess_ev_1', 'custom', 'snippet_copied', '/docs/snippet', 'github.com', 'SG', 'Singapore', 'desktop', 'Firefox', 'Linux', null, null, null, null, null, 0, gmdate('Y-m-d H:i:s', time() - 600)]);

// 3b. Kunjungan bot/crawler (tabel terpisah, tidak memengaruhi metrik pengunjung)
$botSamples = [
    ['Googlebot', '/', 'US'],
    ['Googlebot', '/harga', 'US'],
    ['Bingbot', '/', 'US'],
    ['GPTBot (OpenAI)', '/docs/snippet', 'US'],
    ['ClaudeBot (Anthropic)', '/', 'US'],
    ['AhrefsBot', '/blog/analytics-privasi', 'SG'],
    ['SemrushBot', '/', 'DE'],
    ['Uptime Robot', '/health', 'US'],
    ['curl', '/api/collect.php', 'ID'],
];
foreach ($botSamples as $index => $bot) {
    for ($repeat = 0; $repeat < random_int(2, 6); $repeat++) {
        Database::execute(
            'INSERT INTO bot_hits (site_id, bot_name, path, country_code, user_agent_family, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [
                $site1Id,
                $bot[0],
                $bot[1],
                $bot[2],
                'Bot',
                gmdate('Y-m-d H:i:s', time() - random_int(600, 13 * 86400) - $index * 60),
            ]
        );
    }
}

// Run real rollup engine so daily_site_stats & daily_dimension_stats are populated identically to production!
if (class_exists(\From\Services\AnalyticsService::class)) {
    \From\Services\AnalyticsService::rollupAllSites();
}

// 4. Seed Share Link for Site 1
$shareToken = bin2hex(random_bytes(20));
Database::execute(
    'INSERT INTO share_links (site_id, user_id, token, is_active, watermark_enabled, views_count, last_viewed_at, created_at)
     VALUES (?, ?, ?, 1, 1, 14, ?, ?)',
    [$site1Id, $demoUserId, $shareToken, $now, Database::dateAddUtc($now, '-5 days')]
);

// 5. Seed Uptime Checks & 1 Resolved Incident for Site 1
for ($i = 23; $i >= 0; $i--) {
    $checkedAt = gmdate('Y-m-d H:i:s', time() - ($i * 3600));
    $lat = random_int(95, 240);
    $status = $i === 14 ? 'degraded' : 'up';
    if ($i === 14) {
        $lat = 2340;
    }
    Database::execute(
        'INSERT INTO uptime_checks (site_id, status, http_code, latency_ms, error_message, checked_at)
         VALUES (?, ?, 200, ?, NULL, ?)',
        [$site1Id, $status, $lat, $checkedAt]
    );
}
Database::execute(
    'INSERT INTO uptime_incidents (site_id, started_at, resolved_at, last_notified_at, reason, consecutive_failures, is_open)
     VALUES (?, ?, ?, ?, \'HTTP 503 Service Unavailable (simulasi maintenance singkat)\', 3, 0)',
    [$site1Id, gmdate('Y-m-d H:i:s', time() - (14 * 3600)), gmdate('Y-m-d H:i:s', time() - (13 * 3600)), gmdate('Y-m-d H:i:s', time() - (14 * 3600))]
);

// 6. Seed Security Audit & SEO Audit history
$secHeaders = [
    'strict-transport-security' => 'max-age=31536000; includeSubDomains; preload',
    'content-security-policy' => "default-src 'self'",
    'x-frame-options' => 'SAMEORIGIN',
    'x-content-type-options' => 'nosniff',
    'referrer-policy' => 'strict-origin-when-cross-origin',
    'permissions-policy' => 'camera=(), microphone=(), geolocation=()',
];
$secRecs = [
    ['header' => 'Content-Security-Policy', 'severity' => 'low', 'title' => 'Perkuat CSP', 'recommendation' => 'Tambahkan directive frame-ancestors dan upgrade-insecure-requests pada header CSP Anda.'],
];
Database::execute(
    'INSERT INTO security_audits (site_id, score, grade, https_redirect, ssl_expires_at, headers_json, recommendations_json, error_message, checked_at)
     VALUES (?, 95, \'A\', 1, ?, ?, ?, NULL, ?)',
    [$site1Id, Database::dateAddUtc($now, '+74 days'), json_encode($secHeaders), json_encode($secRecs), Database::dateAddUtc($now, '-2 hours')]
);

$seoIssues = [
    ['severity' => 'medium', 'code' => 'META_DESC_SHORT', 'message' => 'Meta description sedikit lebih pendek dari rentang ideal 120–160 karakter.', 'recommendation' => 'Tambahkan ringkasan value proposition 120–155 karakter.'],
    ['severity' => 'low', 'code' => 'OG_IMAGE_CHECK', 'message' => 'Pastikan URL og:image dapat diakses publik (HTTPS) dan beresolusi 1200x630.', 'recommendation' => 'Tambahkan tag <meta property="og:image" content="https://.../cover.jpg">.'],
];
Database::execute(
    'INSERT INTO seo_audits (site_id, target_url, status_code, title_len, meta_desc_len, h1_count, has_canonical, robots_txt_ok, sitemap_ok, score, issues_json, meta_json, checked_at)
     VALUES (?, ?, 200, 48, 96, 1, 1, 1, 1, 86, ?, ?, ?)',
    [
        $site1Id,
        'https://' . $previewDomain . '/',
        json_encode($seoIssues),
        json_encode(['title' => 'From — Privacy-First Web Analytics SaaS', 'meta_description' => 'Platform analitik web privacy-first.']),
        Database::dateAddUtc($now, '-3 hours'),
    ]
);

// 7. Seed Notifications & Audit Logs
\From\Services\NotificationService::push(
    $demoUserId,
    $site1Id,
    'welcome',
    'info',
    'Selamat Datang di From Analytics',
    'Workspace demo Premium Anda aktif. Jelajahi analitik real-time, SEO diagnostic, audit Security A-F, dan monitor Uptime.'
);
\From\Services\NotificationService::push(
    $demoUserId,
    $site1Id,
    'ssl_ok',
    'info',
    'Sertifikat TLS Sehat (74 hari tersisa)',
    'Domain ' . $previewDomain . ' menggunakan konfigurasi TLS yang baik.'
);
AuditLogger::log($demoUserId, 'site.created', ['domain' => $previewDomain]);
AuditLogger::log($demoUserId, 'subscription.plan_changed', ['to_plan' => 'premium', 'status' => 'active']);

// 8. Also create a Free-tier test user so downgrade / Free gating can be tested anytime
$freeHash = password_hash('DemoFrom2026!', defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
Database::execute(
    'INSERT INTO users (name, email, password_hash, plan_code, status, digest_frequency, self_excluded, is_admin, email_verified_at, created_at, updated_at)
     VALUES (?, ?, ?, \'free\', \'active\', \'none\', 0, 0, ?, ?, ?)',
    ['Budi Santoso (Free Plan)', 'free@from.app', $freeHash, $now, $now, $now]
);
$freeUid = Database::lastInsertId();
SubscriptionService::changePlan($freeUid, 'free', 'active');
$freeSiteKey = Security::generateSiteKey();
Database::execute(
    'INSERT INTO sites (user_id, name, site_key, domain, timezone, is_active, is_locked, uptime_enabled, uptime_url, uptime_fail_threshold, created_by, created_at, updated_at)
     VALUES (?, ?, ?, ?, \'Asia/Jakarta\', 1, 0, 0, NULL, 3, ?, ?, ?)',
    [$freeUid, 'Warung Kopi Lampung', $freeSiteKey, 'warungkopi.example.id', $freeUid, $now, $now]
);
$freeSiteId = Database::lastInsertId();
for ($d = 6; $d >= 0; $d--) {
    $insertRawForSite($freeSiteId, $d, random_int(8, 18));
}
for ($d = 6; $d >= 0; $d--) {
    \From\Services\RollupService::rollupSiteDate($freeSiteId, gmdate('Y-m-d', strtotime("-{$d} days")));
}

// 9. Dedicated superadmin back-office account (akses /admin, bukan tenant demo)
$adminHash = password_hash('AdminFrom2026!', defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
Database::execute(
    'INSERT INTO users (name, email, password_hash, plan_code, status, digest_frequency, self_excluded, is_admin, email_verified_at, created_at, updated_at)
     VALUES (?, ?, ?, \'free\', \'active\', \'none\', 0, 1, ?, ?, ?)',
    ['Superadmin From', 'admin@from.app', $adminHash, $now, $now, $now]
);
$adminUid = Database::lastInsertId();
SubscriptionService::changePlan($adminUid, 'free', 'active');
AuditLogger::log($adminUid, 'admin.seeded', ['note' => 'Akun superadmin awal dibuat oleh seeder']);

echo "[OK] Seeded From workspace successfully.\n";
echo "     Demo Premium : demo@from.app / DemoFrom2026!\n";
echo "     Demo Free    : free@from.app / DemoFrom2026!\n";
echo "     Superadmin   : admin@from.app / AdminFrom2026!  -> /admin\n";
echo "     Preview Site : {$previewDomain} (site_key={$key1})\n";
echo "     Share Link   : /share/{$shareToken}\n";
