<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\Crypto;
use From\Core\Database;

/**
 * SettingsService — konfigurasi aplikasi yang dapat diubah dari antarmuka /admin/settings.
 *
 * Nilai di database menimpa default dari config/config.php + .env. Rahasia
 * (API key gateway, webhook secret, password SMTP) disimpan terenkripsi AES-256-GCM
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
        'branding.app_name' => ['branding', 'Nama aplikasi', 'text', 'From', 'Muncul di judul halaman, email, dan laporan.'],
        'branding.app_url' => ['branding', 'URL aplikasi', 'url', '', 'Dasar URL untuk snippet tracker, share link, dan webhook. Kosongkan untuk memakai APP_URL dari .env.'],
        'branding.support_email' => ['branding', 'Email dukungan', 'email', '', 'Ditampilkan pada halaman billing & email notifikasi.'],
        'branding.tagline' => ['branding', 'Tagline', 'text', 'From raw data to clear reports.', 'Tampil di landing, sidebar, dan laporan.'],
        'branding.meta_description' => ['branding', 'Meta description', 'textarea', 'From — Web Analytics & Monitoring. Privacy-first multi-tenant web analytics, SEO diagnostic lite, security header & TLS hygiene, uptime/latency monitoring, and automated reporting. From raw data to clear reports.', 'Dipakai pada <meta name="description"> halaman publik.'],

        // Pembayaran
        'payment.enabled' => ['payment', 'Aktifkan pembayaran manual', 'bool', '1', 'Jika dimatikan, tenant tidak bisa mengajukan konfirmasi transfer.'],
        'payment.provider' => ['payment', 'Gateway pembayaran', 'select', 'manual', 'manual = verifikasi oleh admin; lainnya memakai webhook gateway.'],
        'payment.merchant_id' => ['payment', 'Merchant / Store ID', 'text', '', 'ID merchant pada gateway.'],
        'payment.api_key' => ['payment', 'API key gateway', 'password', '', 'Disimpan terenkripsi AES-256-GCM.'],
        'payment.webhook_secret' => ['payment', 'Webhook secret', 'password', '', 'Dipakai untuk verifikasi tanda tangan HMAC webhook billing.'],
        'payment.bank_name' => ['payment', 'Nama bank', 'text', '', 'Contoh: BCA, Mandiri, BRI.'],
        'payment.bank_account_number' => ['payment', 'Nomor rekening', 'text', '', 'Ditampilkan ke tenant saat checkout manual.'],
        'payment.bank_account_name' => ['payment', 'Atas nama', 'text', '', 'Nama pemilik rekening.'],
        'payment.qris_image_url' => ['payment', 'URL gambar QRIS', 'url', '', 'Opsional, mis. /assets/img/qris.png.'],
        'payment.currency' => ['payment', 'Mata uang', 'text', 'IDR', 'Kode mata uang yang ditampilkan.'],
        'payment.instructions' => ['payment', 'Instruksi pembayaran', 'textarea', '', 'Tampil di halaman Billing setelah tenant memilih paket.'],
        'payment.auto_activate_on_paid' => ['payment', 'Aktifkan paket otomatis saat lunas', 'bool', '1', 'Saat admin menandai pembayaran lunas, paket tenant langsung berubah.'],

        // Analitik
        'analytics.record_bots' => ['analytics', 'Catat kunjungan bot/crawler', 'bool', '1', 'Bot tetap dicatat (tanpa memakai kuota pageview) agar muncul di laporan robot.'],
        'analytics.report_default_range' => ['analytics', 'Rentang laporan default', 'select', '7d', 'Nilai awal filter tanggal dashboard.'],
        'analytics.retention_note' => ['analytics', 'Catatan retensi data', 'text', '', 'Ditampilkan di halaman laporan, mis. "Raw event 30 hari, rollup 2 tahun".'],

        // Notifikasi
        'notifications.email_from' => ['notifications', 'Email pengirim', 'email', '', 'Alamat From untuk email notifikasi & digest.'],
        'notifications.digest_enabled' => ['notifications', 'Aktifkan digest email', 'bool', '1', 'Digest harian/mingguan sesuai pilihan tenant.'],
        'notifications.slack_webhook' => ['notifications', 'Slack webhook URL', 'password', '', 'Incoming webhook Slack untuk broadcast alert (opsional).'],
        'notifications.telegram_bot_token' => ['notifications', 'Telegram bot token', 'password', '', 'Token bot dari @BotFather (opsional).'],
        'notifications.telegram_chat_id' => ['notifications', 'Telegram chat ID', 'text', '', 'Chat/grup tujuan broadcast Telegram.'],
        'payment.midtrans_server_key' => ['payment', 'Midtrans server key', 'password', '', 'Dipakai untuk membuat transaksi Snap & verifikasi signature webhook.'],
        'payment.midtrans_is_production' => ['payment', 'Midtrans mode produksi', 'bool', '0', 'Matikan untuk sandbox.'],
        'notifications.webhook_retries' => ['notifications', 'Percobaan ulang webhook', 'number', '3', 'Jumlah percobaan kirim ulang webhook alert.'],

        // Email & verifikasi
        'email.transport' => ['email', 'Transport email', 'select', 'log', 'log = tulis ke file log (default aman), mail = fungsi mail() PHP, smtp = koneksi SMTP langsung.'],
        'email.from_address' => ['email', 'Email pengirim', 'email', '', 'Alamat From untuk verifikasi akun, reset password, dan notifikasi billing.'],
        'email.from_name' => ['email', 'Nama pengirim', 'text', '', 'Nama tampilan pada header From.'],
        'email.smtp_host' => ['email', 'SMTP host', 'text', '', 'Contoh: smtp.gmail.com atau mail.domainanda.com.'],
        'email.smtp_port' => ['email', 'SMTP port', 'number', '587', '587 untuk STARTTLS, 465 untuk SSL.'],
        'email.smtp_username' => ['email', 'SMTP username', 'text', '', 'Biasanya alamat email penuh.'],
        'email.smtp_password' => ['email', 'SMTP password', 'password', '', 'Disimpan terenkripsi AES-256-GCM.'],
        'email.smtp_secure' => ['email', 'Keamanan SMTP', 'select', 'tls', 'tls = STARTTLS, ssl = koneksi TLS langsung, none = tanpa enkripsi (tidak disarankan).'],
        'email.require_verification' => ['email', 'Wajib verifikasi email', 'bool', '0', 'Bila aktif, akun baru harus mengklik tautan verifikasi sebelum bisa masuk.']
,
        // Operasional
        'ops.raw_events_retention_days' => ['ops', 'Retensi data mentah (hari)', 'number', '90', 'Batas maksimum penyimpanan raw_events & web vitals; cron membersihkan data lebih lama.'],
        'ops.alert_rules_enabled' => ['ops', 'Aktifkan aturan alert kustom', 'bool', '1', 'Menonaktifkan evaluasi aturan alert pada cron tanpa menghapus aturannya.'],

        // Keamanan
        'security.admin_ip_allowlist' => ['security', 'IP allowlist panel admin', 'text', '', 'Daftar IP/CIDR dipisah koma. Kosong = semua IP diizinkan.'],
        'security.session_samesite' => ['security', 'SameSite cookie sesi', 'select', 'Lax', 'Lax untuk produksi; None dibutuhkan bila dashboard di-embed cross-site.'],
    ];

    private const SELECT_OPTIONS = [
        'payment.provider' => ['manual' => 'Manual (verifikasi admin)', 'midtrans' => 'Midtrans', 'xendit' => 'Xendit', 'tripay' => 'Tripay', 'custom' => 'Custom gateway'],
        'analytics.report_default_range' => ['7d' => '7 hari', '30d' => '30 hari', 'today' => 'Hari ini'],
        'security.session_samesite' => ['Lax' => 'Lax (default produksi)', 'None' => 'None (iframe cross-site)', 'Strict' => 'Strict'],
        'email.transport' => ['log' => 'Log file (default, tanpa SMTP)', 'mail' => 'mail() PHP', 'smtp' => 'SMTP langsung'],
        'email.smtp_secure' => ['tls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => 'Tanpa enkripsi'],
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
                'label' => $meta[1],
                'type' => $meta[2],
                'default' => $meta[3],
                'help' => $meta[4],
                'secret' => $meta[2] === 'password',
                'options' => self::SELECT_OPTIONS[$key] ?? [],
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
