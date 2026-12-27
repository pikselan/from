<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\I18n;
use From\Core\Crypto;
use From\Core\Database;

/**
 * SettingsService — konfigurasi aplikasi yang dapat diubah dari antarmuka /admin/settings.
 *
 * Nilai di database menimpa default dari config/config.php + .env. Rahasia
 * (Gateway API key, webhook secret, password SMTP) disimpan terenkripsi AES-256-GCM
 * dan tidak pernah dikirim balik ke browser dalam bentuk plaintext.
 */
final class SettingsService
{
    private const CACHE_KEY = 'app_settings_cache';

    /**
     * Definisi konfigurasi: key => [grup, label, tipe, default, bantuan].
     * Tipe: text|textarea|bool|select|password|email|url|number
     */
    public const SCHEMA = [
        // Branding
        'branding.app_name' => ['branding', 'Application name', 'text', 'From', 'Shown in page titles, emails, and reports.'],
        'branding.app_url' => ['branding', 'Application URL', 'url', '', 'Base URL for the tracker snippet, share links, and webhooks. Leave empty to use APP_URL from .env.'],
        'branding.support_email' => ['branding', 'Support email', 'email', '', 'Shown on the billing page and in notification emails.'],
        'branding.tagline' => ['branding', 'Tagline', 'text', 'From raw data to clear reports.', 'Shown on the landing page, sidebar, and reports.'],
        'branding.meta_description' => ['branding', 'Meta description', 'textarea', 'From — Web Analytics & Monitoring. Privacy-first multi-tenant web analytics, SEO diagnostic lite, security header & TLS hygiene, uptime/latency monitoring, and automated reporting. From raw data to clear reports.', 'Used for the <meta name="description"> of public pages.'],

        // Payments
        'payment.enabled' => ['payment', 'Enable manual payments', 'bool', '1', 'When off, tenants cannot submit transfer confirmations.'],
        'payment.provider' => ['payment', 'Payment gateway', 'select', 'manual', 'manual = verified by an admin; others use gateway webhooks.'],
        'payment.merchant_id' => ['payment', 'Merchant / Store ID', 'text', '', 'Merchant ID on the gateway.'],
        'payment.api_key' => ['payment', 'Gateway API key', 'password', '', 'Stored encrypted with AES-256-GCM.'],
        'payment.webhook_secret' => ['payment', 'Webhook secret', 'password', '', 'Used to verify the HMAC signature of billing webhooks.'],
        'payment.bank_name' => ['payment', 'Bank name', 'text', '', 'Example: BCA, Mandiri, BRI.'],
        'payment.bank_account_number' => ['payment', 'Account number', 'text', '', 'Shown to tenants during manual checkout.'],
        'payment.bank_account_name' => ['payment', 'Account holder', 'text', '', 'Name of the account owner.'],
        'payment.qris_image_url' => ['payment', 'QRIS image URL', 'url', '', 'Optional, e.g. /assets/img/qris.png.'],
        'payment.currency' => ['payment', 'Currency', 'text', 'IDR', 'Currency code shown in the UI.'],
        'payment.instructions' => ['payment', 'Payment instructions', 'textarea', '', 'Shown on the Billing page after a tenant picks a plan.'],
        'payment.auto_activate_on_paid' => ['payment', 'Auto-activate plan when paid', 'bool', '1', 'When an admin marks a payment as paid, the tenant plan switches immediately.'],

        // Langganan (gate upgrade mandiri)
        'billing.self_service_upgrade' => ['billing', 'Self-service plan switch', 'bool', '0', 'Off (safe default): paid plans only activate after a payment is verified by an admin or confirmed by the gateway webhook. Turn on for demos or internal installs where tenants may switch plans instantly.'],
        'billing.trial_enabled' => ['billing', 'Offer one-time free trial', 'bool', '1', 'Each account may start exactly one trial of a paid plan (recorded in users.trial_used_at). Downgrades never require payment.'],

        // Analitik
        'analytics.record_bots' => ['analytics', 'Record bot/crawler hits', 'bool', '1', 'Bots are still recorded (without using pageview quota) so they appear in the robots report.'],
        'analytics.report_default_range' => ['analytics', 'Default report range', 'select', '7d', 'Initial value of the dashboard date filter.'],
        'analytics.retention_note' => ['analytics', 'Data retention note', 'text', '', 'Shown on the reports page, e.g. "Raw events 30 days, rollups 2 years".'],

        // Notifikasi
        'notifications.email_from' => ['notifications', 'Sender email', 'email', '', 'From address for notification emails & digests.'],
        'notifications.digest_enabled' => ['notifications', 'Enable email digest', 'bool', '1', 'Daily/weekly digest according to each tenant choice.'],
        'notifications.slack_webhook' => ['notifications', 'Slack webhook URL', 'password', '', 'Slack incoming webhook for alert broadcasts (optional).'],
        'notifications.telegram_bot_token' => ['notifications', 'Telegram bot token', 'password', '', 'Bot token from @BotFather (optional).'],
        'notifications.telegram_chat_id' => ['notifications', 'Telegram chat ID', 'text', '', 'Target chat/group for Telegram broadcasts.'],
        'payment.midtrans_server_key' => ['payment', 'Midtrans server key', 'password', '', 'Used to create Snap transactions & verify webhook signatures.'],
        'payment.midtrans_is_production' => ['payment', 'Midtrans production mode', 'bool', '0', 'Turn off for sandbox.'],
        'notifications.webhook_retries' => ['notifications', 'Webhook retries', 'number', '3', 'Number of retries when sending alert webhooks.'],

        // Email & verifikasi
        'email.transport' => ['email', 'Email transport', 'select', 'log', 'log = write to the log file (safe default), mail = PHP mail(), smtp = direct SMTP connection.'],
        'email.from_address' => ['email', 'Sender email', 'email', '', 'From address for account verification, password resets, and billing notifications.'],
        'email.from_name' => ['email', 'Sender name', 'text', '', 'Display name in the From header.'],
        'email.smtp_host' => ['email', 'SMTP host', 'text', '', 'Example: smtp.gmail.com or mail.yourdomain.com.'],
        'email.smtp_port' => ['email', 'SMTP port', 'number', '587', '587 for STARTTLS, 465 for SSL.'],
        'email.smtp_username' => ['email', 'SMTP username', 'text', '', 'Usually the full email address.'],
        'email.smtp_password' => ['email', 'SMTP password', 'password', '', 'Stored encrypted with AES-256-GCM.'],
        'email.smtp_secure' => ['email', 'SMTP security', 'select', 'tls', 'tls = STARTTLS, ssl = direct TLS, none = no encryption (not recommended).'],
        'email.require_verification' => ['email', 'Require email verification', 'bool', '0', 'When on, new accounts must click the verification link before signing in.']
,
        // Operasional
        'ops.raw_events_retention_days' => ['ops', 'Raw data retention (days)', 'number', '90', 'Maximum storage for raw_events & web vitals; cron purges older data.'],
        'ops.alert_rules_enabled' => ['ops', 'Enable custom alert rules', 'bool', '1', 'Skips alert-rule evaluation in cron without deleting the rules.'],

        // Security
        'security.admin_ip_allowlist' => ['security', 'Admin panel IP allowlist', 'text', '', 'Comma-separated IP/CIDR list. Empty = all IPs allowed.'],
        'security.session_samesite' => ['security', 'Session cookie SameSite', 'select', 'Lax', 'Lax for production; None is required when the dashboard is embedded cross-site.'],
    ];

    private const SELECT_OPTIONS = [
        'payment.provider' => ['manual' => 'Manual (admin verified)', 'midtrans' => 'Midtrans', 'xendit' => 'Xendit', 'tripay' => 'Tripay', 'custom' => 'Custom gateway'],
        'analytics.report_default_range' => ['7d' => '7 days', '30d' => '30 days', 'today' => 'Today'],
        'security.session_samesite' => ['Lax' => 'Lax (production default)', 'None' => 'None (cross-site iframe)', 'Strict' => 'Strict'],
        'email.transport' => ['log' => 'Log file (default, no SMTP)', 'mail' => 'mail() PHP', 'smtp' => 'Direct SMTP'],
        'email.smtp_secure' => ['tls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => 'No encryption'],
    ];

    /** @var array<string, string>|null */
    private static ?array $cache = null;

    /**
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        $values = [];
        foreach (self::SCHEMA as $key => $meta) {
            $values[$key] = (string) $meta[3];
        }
        // Fallback ke konfigurasi/.env agar instalasi lama tetap terbaca tanpa menyimpan ulang
        $envPairs = [
            'branding.app_name' => (string) Config::get('app.name', 'From'),
            'branding.app_url' => (string) Config::get('app.url', ''),
            'branding.support_email' => (string) Config::get('mail.from_address', ''),
            'notifications.email_from' => (string) Config::get('mail.from_address', ''),
        'email.from_address' => (string) Config::get('mail.from_address', ''),
        'email.from_name' => (string) Config::get('mail.from_name', ''),
        'email.transport' => (string) Config::get('mail.transport', 'log'),
        'email.smtp_host' => (string) Config::get('mail.smtp_host', ''),
        'email.smtp_port' => (string) Config::get('mail.smtp_port', '587'),
        'email.smtp_username' => (string) Config::get('mail.smtp_username', ''),
            'security.session_samesite' => (string) Config::get('security.session_samesite', 'Lax'),
        ];
        foreach ($envPairs as $key => $value) {
            if ($value !== '' && $values[$key] === '') {
                $values[$key] = $value;
            }
        }
        return $values;
    }

    /**
     * Semua nilai efektif (DB menimpa default). Nilai rahasia dikembalikan terenkripsi
     * bila $decryptSecrets = true, atau string kosong bila false (untuk render UI).
     * @return array<string, string>
     */
    public static function all(bool $decryptSecrets = false): array
    {
        $values = self::defaults();
        try {
            $rows = Database::fetchAll('SELECT setting_key, setting_value, is_secret FROM app_settings');
        } catch (\Throwable) {
            return $values;
        }
        foreach ($rows as $row) {
            $key = (string) $row['setting_key'];
            if (!isset(self::SCHEMA[$key])) {
                continue;
            }
            $raw = $row['setting_value'] !== null ? (string) $row['setting_value'] : '';
            if ((int) $row['is_secret'] === 1) {
                $raw = $decryptSecrets ? (string) (Crypto::decrypt($raw) ?? '') : '';
            }
            $values[$key] = $raw;
        }
        return $values;
    }

    public static function get(string $key, ?string $fallback = null): ?string
    {
        $values = self::all(true);
        $value = $values[$key] ?? null;
        if ($value === null || $value === '') {
            return $fallback;
        }
        return $value;
    }

    public static function appName(): string
    {
        $name = trim((string) self::get('branding.app_name', ''));
        return $name !== '' ? $name : 'From';
    }

    public static function appUrl(): string
    {
        $url = trim((string) self::get('branding.app_url', ''));
        if ($url === '') {
            $url = (string) Config::get('app.url', '');
        }
        return rtrim($url, '/');
    }

    public static function isSecret(string $key): bool
    {
        return (self::SCHEMA[$key][2] ?? '') === 'password';
    }

    /**
     * Konfigurasi pembayaran efektif (nilai rahasia terdekripsi) untuk halaman tenant.
     * @return array<string, string>
     */
    public static function payment(): array
    {
        $values = self::all(true);
        $secretFallback = (string) Config::get('billing.webhook_secret', '');
        if (($values['payment.webhook_secret'] ?? '') === '') {
            $values['payment.webhook_secret'] = $secretFallback;
        }
        return $values;
    }

    public static function paymentEnabled(): bool
    {
        return (string) self::get('payment.enabled', '1') === '1';
    }

    public static function recordBots(): bool
    {
        return (string) self::get('analytics.record_bots', '1') === '1';
    }

    /**
     * @return array<string, array<string, string>>
     */
    /**
     * Key rahasia yang sudah memiliki nilai tersimpan (untuk menampilkan status "sudah diset").
     * @return list<string>
     */
    public static function savedSecrets(): array
    {
        try {
            $rows = Database::fetchAll('SELECT setting_key FROM app_settings WHERE is_secret = 1 AND setting_value IS NOT NULL AND setting_value <> ?', ['']);
        } catch (\Throwable) {
            return [];
        }
        return array_map(static fn(array $row): string => (string) $row['setting_key'], $rows);
    }

    public static function selectOptions(): array
    {
        return self::SELECT_OPTIONS;
    }

    /**
     * @return array<string, array<string, array<string, mixed>>> grup => key => meta
     */
    public static function grouped(): array
    {
        $groups = [];
        foreach (self::SCHEMA as $key => $meta) {
            $groups[(string) $meta[0]][$key] = [
                'label' => I18n::t((string) $meta[1]),
                'type' => $meta[2],
                'default' => $meta[3],
                'help' => I18n::t((string) $meta[4]),
                'secret' => $meta[2] === 'password',
                'options' => array_map(static fn(string $label): string => I18n::t($label), self::SELECT_OPTIONS[$key] ?? []),
            ];
        }
        return $groups;
    }

    /**
     * Simpan perubahan dari form admin.
     * @param array<string, mixed> $input
     * @return array{ok: bool, errors: list<string>, changed: list<string>}
     */
    public static function save(array $input, ?int $actorId): array
    {
        // Form memakai name="s[key]" agar PHP tidak mengubah titik pada nama field menjadi underscore.
        if (isset($input['s']) && is_array($input['s'])) {
            $input = $input['s'];
        }
        $errors = [];
        $changed = [];
        $now = Database::nowUtc();

        foreach (array_keys(self::SCHEMA) as $key) {
            if (!array_key_exists($key, $input) && !self::isSecret($key)) {
                continue;
            }
            $meta = self::SCHEMA[$key];
            $type = (string) $meta[2];
            $incoming = $input[$key] ?? '';

            if ($type === 'password') {
                $clear = (string) ($input[$key . '__clear'] ?? '') === '1';
                $raw = is_string($incoming) ? trim($incoming) : '';
                if ($clear) {
                    self::write($key, null, true, $actorId, $now);
                    $changed[] = $key;
                    continue;
                }
                if ($raw === '') {
                    continue; // biarkan nilai lama
                }
                if (mb_strlen($raw) < 8) {
                    $errors[] = $meta[1] . ' minimal 8 karakter.';
                    continue;
                }
                self::write($key, $raw, true, $actorId, $now);
                $changed[] = $key;
                continue;
            }

            if ($type === 'bool') {
                $value = ((string) $incoming === '1') ? '1' : '0';
            } else {
                $value = is_string($incoming) ? trim($incoming) : '';
            }

            if ($type === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $errors[] = $meta[1] . ' bukan alamat email yang valid.';
                continue;
            }
            if ($type === 'url' && $value !== '' && !preg_match('#^https?://#i', $value)) {
                $errors[] = $meta[1] . ' harus diawali http:// atau https://.';
                continue;
            }
            if ($type === 'number' && $value !== '' && (!ctype_digit($value) || (int) $value < 0 || (int) $value > 10)) {
                $errors[] = $meta[1] . ' harus angka 0–10.';
                continue;
            }
            if ($type === 'select' && $value !== '' && !array_key_exists($value, self::SELECT_OPTIONS[$key] ?? [])) {
                $errors[] = $meta[1] . ' berisi pilihan yang tidak dikenal.';
                continue;
            }
            if ($key === 'security.admin_ip_allowlist' && $value !== '' && !self::validIpList($value)) {
                $errors[] = 'IP allowlist berisi entri yang tidak valid (gunakan IP atau CIDR dipisah koma).';
                continue;
            }
            if (mb_strlen($value) > 2000) {
                $errors[] = $meta[1] . ' terlalu panjang (maks 2000 karakter).';
                continue;
            }

            self::write($key, $value, false, $actorId, $now);
            $changed[] = $key;
        }

        self::$cache = null;
        if ($changed !== []) {
            AuditLogger::log($actorId, 'admin.settings_updated', ['keys' => array_values(array_unique($changed))]);
        }

        return ['ok' => $errors === [], 'errors' => $errors, 'changed' => array_values(array_unique($changed))];
    }

    private static function write(string $key, ?string $value, bool $secret, ?int $actorId, string $now): void
    {
        $stored = $secret && $value !== null ? Crypto::encrypt($value) : $value;
        $existing = Database::fetchOne('SELECT setting_key FROM app_settings WHERE setting_key = ?', [$key]);
        if ($existing === null) {
            Database::execute(
                'INSERT INTO app_settings (setting_key, setting_value, is_secret, updated_by, updated_at) VALUES (?, ?, ?, ?, ?)',
                [$key, $stored, $secret ? 1 : 0, $actorId, $now]
            );
            return;
        }
        Database::execute(
            'UPDATE app_settings SET setting_value = ?, is_secret = ?, updated_by = ?, updated_at = ? WHERE setting_key = ?',
            [$stored, $secret ? 1 : 0, $actorId, $now, $key]
        );
    }

    private static function validIpList(string $value): bool
    {
        foreach (explode(',', $value) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '/')) {
                [$ip, $mask] = array_pad(explode('/', $entry, 2), 2, '');
                if (!filter_var($ip, FILTER_VALIDATE_IP) || !ctype_digit($mask) || (int) $mask > 128) {
                    return false;
                }
                continue;
            }
            if (!filter_var($entry, FILTER_VALIDATE_IP)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Cek apakah IP klien saat ini diizinkan masuk panel admin.
     */
    public static function adminIpAllowed(string $ip): bool
    {
        $list = trim((string) self::get('security.admin_ip_allowlist', ''));
        if ($list === '') {
            return true;
        }
        foreach (explode(',', $list) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '/')) {
                if (self::ipInCidr($ip, $entry)) {
                    return true;
                }
                continue;
            }
            if ($entry === $ip) {
                return true;
            }
        }
        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, '32');
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        if ($remainder === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $remainder)) & 0xFF);
        return ($ipBin[$bytes] & $mask) === ($subnetBin[$bytes] & $mask);
    }
}
