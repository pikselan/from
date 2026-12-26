<?php
/**
 * From — konfigurasi aplikasi
 * Salin ke config/config.php lalu isi nilai produksi.
 * File config.php TIDAK boleh masuk Git / tidak boleh bisa diakses via web.
 */
declare(strict_types=1);

return [
    'app_name'       => 'From',
    'app_url'        => 'https://analytics.domain-anda.com', // tanpa trailing slash
    'base_path'      => dirname(__DIR__),                    // root repo, di luar public/
    'public_path'    => dirname(__DIR__) . '/public',

    'db_host'        => 'localhost',
    'db_port'        => 3306,
    'db_name'        => 'cpaneluser_from',
    'db_user'        => 'cpaneluser_from',
    'db_pass'        => '',
    'db_charset'     => 'utf8mb4',

    //盐: gunakan `openssl rand -hex 32`, jangan pernah ubah setelah produksi
    'salt'           => 'REPLACE_WITH_64_HEX_RANDOM_SALT',
    'encryption_key' => 'REPLACE_WITH_64_HEX_RANDOM_ENCRYPTION_KEY',
    'payment_webhook_secret' => 'REPLACE_WITH_GATEWAY_HMAC_SECRET',
    'payment_admin_token'    => '', // opsional: token admin untuk verifikasi pembayaran manual via API

    'cookie_secure'  => true,   // true bila HTTPS (wajib di produksi)
    'cookie_path'    => '/',
    'session_days'   => 14,
    'grace_days'     => 3,      // anti-boncos: 2–3 hari setelah kuota 100%
    'raw_retention_days' => 14, // 7–30 hari

    // Probe guard (invariant: <= 10 detik, <= 1 MB)
    'probe_connect_timeout' => 4,
    'probe_total_timeout'   => 8,
    'probe_max_bytes'       => 1048576,
    'probe_max_redirects'   => 3,

    // Uptime
    'uptime_fail_threshold' => 3,
    'uptime_degraded_ms'    => 2000,
    'alert_cooldown_min'    => 30,

    'mail_from'      => 'noreply@domain-anda.com',
    'mail_from_name' => 'From Analytics',

    'timezone'       => 'Asia/Jakarta',

    // Opsional: path absolut MaxMind GeoLite2 City .mmdb
    'geoip_mmdb'     => dirname(__DIR__) . '/storage/geoip/GeoLite2-City.mmdb',
];
