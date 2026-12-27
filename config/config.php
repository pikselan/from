<?php

declare(strict_types=1);

/**
 * From Application Configuration
 * Kept outside public/ document root.
 * Priority: System ENV -> external ../from-secrets/local.php -> config/local.php -> defaults.
 */

$rootDir = dirname(__DIR__);

// Lightweight .env parser (no external dependencies)
$envFile = $rootDir . '/.env';
if (is_file($envFile) && is_readable($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines !== false) {
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $trimmed, 2);
            $k = trim($k);
            $v = trim($v);
            if ((str_starts_with($v, '"') && str_ends_with($v, '"')) || (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
                $v = substr($v, 1, -1);
            }
            if ($k !== '' && getenv($k) === false) {
                putenv($k . '=' . $v);
                $_ENV[$k] = $v;
            }
        }
    }
}

$env = static function (string $key, string $default): string {
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string) $val;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    return $default;
};

$envBool = static function (string $key, bool $default) use ($env): bool {
    $raw = strtolower(trim($env($key, $default ? 'true' : 'false')));
    return in_array($raw, ['1', 'true', 'yes', 'on'], true);
};

$appUrl = rtrim($env('APP_URL', ''), '/');
if ($appUrl === '') {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8080';
    $appUrl = ($https ? 'https://' : 'http://') . $host;
}

// Deterministic local fallback keys stored outside public/ (override via .env or local.php in production)
$secretStoreFile = $rootDir . '/storage/.app_secrets.json';
$generatedSecrets = [
    'encryption_key' => '',
    'privacy_salt' => '',
    'webhook_secret' => '',
];
if (is_file($secretStoreFile) && is_readable($secretStoreFile)) {
    $decoded = json_decode((string) file_get_contents($secretStoreFile), true);
    if (is_array($decoded)) {
        $generatedSecrets = array_merge($generatedSecrets, $decoded);
    }
} else {
    $generatedSecrets = [
        'encryption_key' => bin2hex(random_bytes(32)),
        'privacy_salt' => bin2hex(random_bytes(32)),
        'webhook_secret' => bin2hex(random_bytes(24)),
    ];
    if (is_dir($rootDir . '/storage') && is_writable($rootDir . '/storage')) {
        @file_put_contents($secretStoreFile, json_encode($generatedSecrets, JSON_PRETTY_PRINT), LOCK_EX);
        @chmod($secretStoreFile, 0600);
    }
}

$config = [
    'app' => [
        'name' => $env('APP_NAME', 'From'),
        'url' => $appUrl,
        'env' => $env('APP_ENV', 'production'),
        'debug' => $envBool('APP_DEBUG', false),
        'timezone' => $env('APP_TIMEZONE', 'Asia/Jakarta'),
        'root_dir' => $rootDir,
        'public_dir' => $rootDir . '/public',
        'storage_dir' => $rootDir . '/storage',
        'encryption_key' => $env('APP_ENCRYPTION_KEY', $generatedSecrets['encryption_key']),
        'privacy_hash_salt' => $env('PRIVACY_HASH_SALT', $generatedSecrets['privacy_salt']),
        'billing_webhook_secret' => $env('BILLING_WEBHOOK_SECRET', $generatedSecrets['webhook_secret']),
    ],
    'db' => [
        'driver' => strtolower($env('DB_DRIVER', 'sqlite')), // 'mysql' (MariaDB 10.11/MySQL 8) or 'sqlite'
        'host' => $env('DB_HOST', '127.0.0.1'),
        'port' => (int) $env('DB_PORT', '3306'),
        'name' => $env('DB_NAME', 'from_analytics'),
        'user' => $env('DB_USER', 'from_user'),
        'pass' => $env('DB_PASS', ''),
        'charset' => $env('DB_CHARSET', 'utf8mb4'),
        'sqlite_path' => $env('DB_SQLITE_PATH', $rootDir . '/storage/app.db'),
    ],
    'security' => [
        'quota_grace_days' => max(2, min(3, (int) $env('QUOTA_GRACE_DAYS', '3'))),
        'collector_rate_limit_per_min' => max(10, (int) $env('COLLECTOR_RATE_LIMIT_PER_MIN', '120')),
        'session_name' => 'FROMSESSID',
        'csrf_header' => 'X-CSRF-Token',
        // Lax is the safe default. Arena/sandbox preview hosts are embedded in a cross-site
        // iframe over HTTPS, which requires SameSite=None (+ Secure) to keep the session alive.
        'session_samesite' => $env('SESSION_SAMESITE', 'Lax'),
        'preview_host_suffix' => $env('PREVIEW_HOST_SUFFIX', '.e2b.app'),
        'allow_private_probes_for_tests' => $envBool('ALLOW_PRIVATE_PROBES_FOR_TESTS', false),
        'probe_timeout_sec' => 10,
        'probe_max_bytes' => 1048576, // 1 MB hard cap
        'probe_max_redirects' => 3,
    ],
    'mail' => [
        'from_address' => $env('MAIL_FROM_ADDRESS', 'noreply@from.app'),
        'from_name' => $env('MAIL_FROM_NAME', 'From Analytics'),
        'transport' => $env('MAIL_TRANSPORT', 'log'), // 'mail' or 'log'
    ],
    'geoip' => [
        'mmdb_city_path' => $env('GEOIP_CITY_MMDB', $rootDir . '/storage/geoip/GeoLite2-City.mmdb'),
        'mmdb_country_path' => $env('GEOIP_COUNTRY_MMDB', $rootDir . '/storage/geoip/GeoLite2-Country.mmdb'),
    ],
    'backup' => [
        'dir' => $env('BACKUP_DIR', $rootDir . '/storage/backups'),
        'retention_days' => max(1, (int) $env('BACKUP_RETENTION_DAYS', '14')),
        'rsync_target' => $env('BACKUP_RSYNC_TARGET', ''),
        'rsync_options' => $env('BACKUP_RSYNC_OPTIONS', '-az --delete'),
    ],
    'monitoring' => [
        'uptime_degraded_ms' => 2000,
        'alert_cooldown_minutes' => 30,
        'ssl_expiry_warn_days' => 14,
    ],
    'billing' => [
        // Panjang uji coba paket berbayar (sekali per akun). 1–30 hari.
        'trial_days' => max(1, min(30, (int) $env('BILLING_TRIAL_DAYS', '14'))),
        // Paket internal yang tidak pernah dijual & tidak muncul di halaman billing.
        'internal_plans' => ['unlimited'],
    ],
    'plans' => [
        'free' => [
            'code' => 'free',
            'name' => 'Free',
            'tagline' => 'Start From the essentials.',
            'price_idr' => 0,
            'max_domains' => 1,
            'monthly_pageviews' => 10000,
            'retention_days' => 14,
            'raw_retention_days' => 7,
            'core_metrics' => true,
            'realtime' => true,
            'dimensions' => ['page', 'country', 'device', '404_path'],
            'export_csv' => false,
            'export_xlsx' => false,
            'max_share_links' => 0,
            'share_watermark' => true,
            'api_key' => false,
            'team_members' => false,
            'max_team_members' => 0,
            'custom_cname' => false,
            'custom_events' => false,
            'digest_options' => ['none'],
            'seo_auto_schedule' => null, // manual only, 1x/day
            'security_manual_per_day' => 1,
            'uptime_auto' => false,
            'uptime_alerts' => false,
            'webhook_alerts' => false,
            'ssl_expiry_alert' => false,
            'audit_interval_hours' => 24,
        ],
        'starter' => [
            'code' => 'starter',
            'name' => 'Starter',
            'tagline' => 'Grow From data to decisions.',
            'price_idr' => 25000,
            'max_domains' => 5,
            'monthly_pageviews' => 150000,
            'retention_days' => 180, // 6 bulan
            'raw_retention_days' => 30,
            'core_metrics' => true,
            'realtime' => true,
            'dimensions' => ['page', 'country', 'device', '404_path', 'referrer', 'os', 'browser', 'utm_source', 'utm_medium', 'utm_campaign'],
            'export_csv' => true,
            'export_xlsx' => false,
            'max_share_links' => 1,
            'share_watermark' => true,
            'api_key' => false,
            'team_members' => false,
            'max_team_members' => 0,
            'custom_cname' => false,
            'custom_events' => false,
            'digest_options' => ['none', 'weekly'],
            'seo_auto_schedule' => 'weekly',
            'security_manual_per_day' => 10,
            'uptime_auto' => true,
            'uptime_alerts' => true,
            'webhook_alerts' => false,
            'ssl_expiry_alert' => false,
            'audit_interval_hours' => 168, // mingguan
        ],
        'premium' => [
            'code' => 'premium',
            'name' => 'Premium',
            'tagline' => 'Scale From monitoring to full visibility.',
            'price_idr' => 100000,
            'max_domains' => 25,
            'monthly_pageviews' => 1000000,
            'retention_days' => 730, // 2 tahun
            'raw_retention_days' => 30,
            'core_metrics' => true,
            'realtime' => true,
            'dimensions' => ['page', 'country', 'city', 'device', '404_path', 'referrer', 'os', 'browser', 'utm_source', 'utm_medium', 'utm_campaign', 'event'],
            'export_csv' => true,
            'export_xlsx' => true,
            'max_share_links' => 10,
            'share_watermark' => true,
            'api_key' => true,
            'team_members' => true,
            'max_team_members' => 5, // 1 owner + 4 seats? total anggota tim yang dapat diundang
            'custom_cname' => true,
            'custom_events' => true,
            'digest_options' => ['none', 'daily', 'weekly'],
            'seo_auto_schedule' => 'frequent',
            'security_manual_per_day' => 50,
            'uptime_auto' => true,
            'uptime_alerts' => true,
            'webhook_alerts' => true,
            'ssl_expiry_alert' => true,
            'audit_interval_hours' => 24,
        ],
        // Paket internal untuk superadmin: tanpa tagihan bulanan dan tanpa batas
        // resource (lebih tinggi dari Premium). Tidak pernah dijual ke tenant dan
        // tidak dirender di halaman billing — lihat SubscriptionService::publicPlans().
        'unlimited' => [
            'code' => 'unlimited',
            'name' => 'Unlimited',
            'tagline' => 'Superadmin — no monthly billing, no resource limits.',
            'unlimited' => true,
            'internal' => true,
            'price_idr' => 0,
            'max_domains' => 100000,
            'monthly_pageviews' => 1000000000,
            'retention_days' => 3650, // 10 tahun
            'raw_retention_days' => 365, // 1 tahun data mentah
            'core_metrics' => true,
            'realtime' => true,
            'dimensions' => [
                'page', 'country', 'city', 'device', '404_path', 'referrer', 'os', 'browser',
                'utm_source', 'utm_medium', 'utm_campaign', 'event',
            ],
            'advanced_dims' => true,
            'export_csv' => true,
            'export_xlsx' => true,
            'max_share_links' => 1000,
            'share_watermark' => true,
            'api_key' => true,
            'team_members' => true,
            'max_team_members' => 100,
            'custom_cname' => true,
            'custom_events' => true,
            'digest_options' => ['none', 'daily', 'weekly'],
            'seo_auto_schedule' => 'frequent',
            'security_manual_per_day' => 1000,
            'uptime_auto' => true,
            'uptime_alerts' => true,
            'webhook_alerts' => true,
            'ssl_expiry_alert' => true,
            'audit_interval_hours' => 1,
        ],
    ],
];

// Load external secret config outside public/ if present
$externalConfigCandidates = [
    dirname($rootDir) . '/from-secrets/local.php',
    $rootDir . '/config/local.php',
];

foreach ($externalConfigCandidates as $localFile) {
    if (is_file($localFile) && is_readable($localFile)) {
        $override = require $localFile;
        if (is_array($override)) {
            $config = array_replace_recursive($config, $override);
        }
    }
}

// Allow explicit APP_URL from request host in preview/sandbox when APP_URL was not overridden
if (getenv('APP_URL') === false && isset($_SERVER['HTTP_HOST']) && !defined('FROM_CLI_MODE')) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $scheme = $https ? 'https' : 'http';
    $reqHost = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', (string) $_SERVER['HTTP_HOST']);
    if ($reqHost !== '') {
        $config['app']['url'] = $scheme . '://' . $reqHost;
    }
}

return $config;
