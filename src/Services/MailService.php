<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\I18n;
use From\Core\Database;
use From\Core\Logger;

/**
 * MailService — pengiriman email aplikasi dengan tiga transport: `log` (default,
 * ditulis ke log + tabel email_outbox), `mail()` PHP, dan `smtp` (socket murni,
 * mendukung STARTTLS/SSL tanpa dependensi Composer).
 *
 * Semua pengiriman dicatat ke `email_outbox` agar admin dapat memantau kegagalan
 * di /admin/ops dan cron dapat mencoba ulang (`cron/run.php --module=mail`).
 */
final class MailService
{
    /** @return array{transport: string, host: string, port: int, username: string, password: string, secure: string, from_address: string, from_name: string} */
    public static function config(): array
    {
        $transport = strtolower((string) (SettingsService::get('email.transport') ?? Config::get('mail.transport', 'log')));
        if (!in_array($transport, ['log', 'mail', 'smtp'], true)) {
            $transport = 'log';
        }
        return [
            'transport' => $transport,
            'host' => (string) (SettingsService::get('email.smtp_host') ?? Config::get('mail.smtp_host', '')),
            'port' => (int) (SettingsService::get('email.smtp_port') ?? Config::get('mail.smtp_port', 587)),
            'username' => (string) (SettingsService::get('email.smtp_username') ?? Config::get('mail.smtp_username', '')),
            'password' => (string) (SettingsService::get('email.smtp_password') ?? Config::get('mail.smtp_password', '')),
            'secure' => strtolower((string) (SettingsService::get('email.smtp_secure') ?? 'tls')),
            'from_address' => (string) (SettingsService::get('email.from_address') ?: SettingsService::get('notifications.email_from') ?: Config::get('mail.from_address', 'noreply@from.app')),
            'from_name' => (string) (SettingsService::get('email.from_name') ?: SettingsService::get('branding.app_name') ?: Config::get('mail.from_name', 'From')),
        ];
    }

    public static function transport(): string
    {
        return self::config()['transport'];
    }

    /**
     * Kirim email segera (tanpa antrean). Hasil selalu dicatat ke email_outbox.
     */
    public static function send(string $to, string $subject, string $body): bool
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $cfg = self::config();
        $outboxId = self::record($to, $subject, $body, $cfg['transport']);
        [$ok, $error] = self::deliver($cfg, $to, $subject, $body);
        self::markResult($outboxId, $ok, $error);
        if (!$ok) {
            Logger::warning('mail', 'Email delivery failed', ['to' => $to, 'transport' => $cfg['transport'], 'error' => $error]);
        }
        return $ok;
    }

    /**
     * Simpan ke antrean; dikirim oleh cron (`--module=mail`).
     */
    public static function queue(string $to, string $subject, string $body): int
    {
        return self::record(trim($to), $subject, $body, self::transport(), 'queued');
    }

    /**
     * Proses antrean (dipanggil cron). Maksimal 3 percobaan per email.
     * @return array{sent: int, failed: int, skipped: int}
     */
    public static function flush(int $limit = 25): array
    {
        $rows = Database::fetchAll(
            "SELECT id, to_email, subject, body FROM email_outbox WHERE status = 'queued' AND attempts < 3 ORDER BY id ASC LIMIT " . max(1, $limit)
        );
        $cfg = self::config();
        $sent = 0;
        $failed = 0;
        foreach ($rows as $row) {
            [$ok, $error] = self::deliver($cfg, (string) $row['to_email'], (string) $row['subject'], (string) $row['body']);
            self::markResult((int) $row['id'], $ok, $error);
            $ok ? $sent++ : $failed++;
        }
        return ['sent' => $sent, 'failed' => $failed, 'skipped' => max(0, count($rows) - $sent - $failed)];
    }

    /**
     * @return array{queued: int, failed: int, sent_24h: int}
     */
    public static function stats(): array
    {
        return [
            'queued' => (int) Database::fetchValue("SELECT COUNT(*) FROM email_outbox WHERE status = 'queued'"),
            'failed' => (int) Database::fetchValue("SELECT COUNT(*) FROM email_outbox WHERE status = 'failed'"),
            'sent_24h' => (int) Database::fetchValue("SELECT COUNT(*) FROM email_outbox WHERE status = 'sent' AND created_at >= ?", [Database::utcNowMinusDays(1)]),
        ];
    }

    private static function record(string $to, string $subject, string $body, string $transport, string $status = 'queued'): int
    {
        Database::execute(
            'INSERT INTO email_outbox (to_email, subject, body, transport, status, attempts, last_error, sent_at, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, NULL, ?)',
            [$to, mb_substr($subject, 0, 255), $body, $transport, $status, Database::nowUtc()]
        );
        return (int) Database::fetchValue('SELECT MAX(id) FROM email_outbox');
    }

    private static function markResult(int $outboxId, bool $ok, ?string $error): void
    {
        if ($outboxId <= 0) {
            return;
        }
        Database::execute(
            'UPDATE email_outbox SET status = ?, attempts = attempts + 1, last_error = ?, sent_at = ? WHERE id = ?',
            [$ok ? 'sent' : 'failed', $ok ? null : mb_substr((string) $error, 0, 500), $ok ? Database::nowUtc() : null, $outboxId]
        );
    }

    /**
     * @param array<string, mixed> $cfg
     * @return array{0: bool, 1: ?string}
     */
    private static function deliver(array $cfg, string $to, string $subject, string $body): array
    {
        $from = (string) $cfg['from_address'];
        $fromName = (string) $cfg['from_name'];
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $from = 'noreply@from.app';
        }

        switch ((string) $cfg['transport']) {
            case 'mail':
                if (!function_exists('mail')) {
                    return [false, I18n::t('mail() is not available')];
                }
                $headers = [
                    'From: ' . self::encodeHeader($fromName) . ' <' . $from . '>',
                    'MIME-Version: 1.0',
                    'Content-Type: text/plain; charset=UTF-8',
                    'X-Mailer: FromAnalytics/2.0',
                ];
                $ok = @mail($to, self::encodeHeader($subject), $body, implode("\r\n", $headers));
                Logger::info('mail', I18n::t('Email dispatched via mail()'), ['to' => $to, 'ok' => $ok]);
                return [$ok, $ok ? null : I18n::t('mail() failed')];

            case 'smtp':
                return self::smtpDeliver($cfg, $from, $fromName, $to, $subject, $body);

            default:
                Logger::info('mail', I18n::t('Email written to the transport log'), [
                    'to' => $to,
                    'subject' => $subject,
                    'preview' => mb_substr($body, 0, 300),
                ]);
                return [true, null];
        }
    }

    /**
     * @param array<string, mixed> $cfg
     * @return array{0: bool, 1: ?string}
     */
    private static function smtpDeliver(array $cfg, string $from, string $fromName, string $to, string $subject, string $body): array
    {
        $host = (string) $cfg['host'];
        $port = (int) $cfg['port'];
        if ($host === '' || $port <= 0) {
            return [false, I18n::t('SMTP host/port not configured')];
        }
        $secure = (string) $cfg['secure'];
        $prefix = $secure === 'ssl' ? 'ssl://' : 'tcp://';
        $socket = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, 15);
        if ($socket === false) {
            return [false, 'koneksi SMTP gagal: ' . $errstr . ' (' . $errno . ')'];
        }
        stream_set_timeout($socket, 15);
        try {
            if (!self::expect($socket, [220])) {
                return [false, 'banner SMTP tidak valid'];
            }
            $ehloHost = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), PHP_URL_HOST) ?: 'localhost';
            self::command($socket, 'EHLO ' . $ehloHost);
            self::expect($socket, [250]);
            if ($secure === 'tls') {
                self::command($socket, 'STARTTLS');
                if (!self::expect($socket, [220])) {
                    return [false, 'STARTTLS ditolak'];
                }
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    return [false, 'negosiasi TLS gagal'];
                }
                self::command($socket, 'EHLO ' . $ehloHost);
                self::expect($socket, [250]);
            }
            if ((string) $cfg['username'] !== '') {
                self::command($socket, 'AUTH LOGIN');
                self::expect($socket, [334]);
                self::command($socket, base64_encode((string) $cfg['username']));
                self::expect($socket, [334]);
                self::command($socket, base64_encode((string) $cfg['password']));
                if (!self::expect($socket, [235])) {
                    return [false, 'autentikasi SMTP ditolak'];
                }
            }
            self::command($socket, 'MAIL FROM:<' . $from . '>');
            if (!self::expect($socket, [250])) {
                return [false, 'MAIL FROM ditolak'];
            }
            self::command($socket, 'RCPT TO:<' . $to . '>');
            if (!self::expect($socket, [250, 251])) {
                return [false, 'RCPT TO ditolak'];
            }
            self::command($socket, 'DATA');
            if (!self::expect($socket, [354])) {
                return [false, 'DATA ditolak'];
            }
            $data = 'From: ' . self::encodeHeader($fromName) . ' <' . $from . ">\r\n"
                . 'To: <' . $to . ">\r\n"
                . 'Subject: ' . self::encodeHeader($subject) . "\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . str_replace("\n.", "\n..", $body) . "\r\n.";
            fwrite($socket, $data . "\r\n");
            if (!self::expect($socket, [250])) {
                return [false, 'pesan ditolak server SMTP'];
            }
            self::command($socket, 'QUIT');
            Logger::info('mail', 'Email dispatched via SMTP', ['to' => $to, 'host' => $host]);
            return [true, null];
        } finally {
            @fclose($socket);
        }
    }

    private static function command($socket, string $line): void
    {
        fwrite($socket, $line . "\r\n");
    }

    /** @param list<int> $codes */
    private static function expect($socket, array $codes): bool
    {
        $response = '';
        while (($line = fgets($socket, 512)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        $code = (int) substr($response, 0, 3);
        return in_array($code, $codes, true);
    }

    private static function encodeHeader(string $value): string
    {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    /** Template HTML/teks standar aplikasi. */
    public static function template(string $title, string $bodyText, ?string $ctaLabel = null, ?string $ctaUrl = null): string
    {
        $appName = SettingsService::appName();
        $lines = [$title, str_repeat('=', mb_strlen($title)), '', $bodyText, ''];
        if ($ctaLabel !== null && $ctaUrl !== null) {
            $lines[] = $ctaLabel . ': ' . $ctaUrl;
            $lines[] = '';
        }
        $lines[] = '— ' . $appName . ' (' . SettingsService::appUrl() . ')';
        $lines[] = 'Email otomatis, tidak perlu dibalas.';
        return implode("\n", $lines);
    }
}
