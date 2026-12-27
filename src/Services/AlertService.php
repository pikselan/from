<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Cache;
use From\Core\Config;
use From\Core\Crypto;
use From\Core\Database;
use From\Core\Logger;
use From\Core\SsrfGuard;

/**
 * Notification & Alert Delivery Service:
 * - Email delivery (mail / rotated log fallback + in-app notification)
 * - Signed Webhook delivery (AES-256-GCM decrypted URL & secret, SSRF-guarded!)
 * - Cooldown enforcement to prevent alert storms
 */
final class AlertService
{
    /**
     * Send email via configured transport ('mail' or 'log') and log cleanly without creating tiny files.
     */
    public static function sendEmail(string $toEmail, string $subject, string $body): bool
    {
        $to = trim($toEmail);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $fromAddr = (string) Config::get('mail.from_address', 'noreply@from.app');
        $fromName = (string) Config::get('mail.from_name', 'From Analytics');
        $transport = strtolower((string) Config::get('mail.transport', 'log'));

        if ($transport === 'mail' && function_exists('mail')) {
            $headers = [
                'From: ' . sprintf('=%s= <%s>', 'UTF-8?B?' . base64_encode($fromName) . '?=', $fromAddr),
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'X-Mailer: FromAnalytics/1.0',
            ];
            $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers));
            Logger::info('mail', 'Email dispatched via mail()', ['to' => $to, 'subject' => $subject, 'ok' => $ok]);
            return $ok;
        }

        Logger::info('mail', 'Email queued to log transport', [
            'to' => $to,
            'subject' => $subject,
            'preview' => mb_substr($body, 0, 300),
        ]);
        return true;
    }

    /**
     * Deliver signed JSON webhook alert for Premium users (AES-256-GCM decrypted, SSRF-guarded).
     *
     * @param array<string, mixed> $payload
     * @return array{sent: bool, status_code: int, error: ?string}
     */
    public static function sendWebhook(int $ownerUserId, string $eventName, array $payload, bool $allowPrivateForTests = false): array
    {
        $user = Database::fetchOne(
            'SELECT id, plan_code, is_admin, webhook_url_enc, webhook_secret_enc FROM users WHERE id = ?',
            [$ownerUserId]
        );
        if ($user === null) {
            return ['sent' => false, 'status_code' => 0, 'error' => 'User not found'];
        }

        $plan = SubscriptionService::planForUserRow($user);
        if (empty($plan['webhook_alerts'])) {
            return ['sent' => false, 'status_code' => 0, 'error' => 'Webhook alerts require Premium plan'];
        }

        $url = Crypto::decrypt($user['webhook_url_enc'] ?? null);
        if ($url === null || trim($url) === '') {
            return ['sent' => false, 'status_code' => 0, 'error' => 'Webhook URL not configured'];
        }

        $secret = Crypto::decrypt($user['webhook_secret_enc'] ?? null);
        $bodyObj = [
            'event' => $eventName,
            'sent_at' => Database::nowUtc(),
            'data' => $payload,
        ];
        $jsonBody = json_encode($bodyObj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonBody === false) {
            return ['sent' => false, 'status_code' => 0, 'error' => 'JSON encode failed'];
        }

        $sigHeader = '';
        if ($secret !== null && $secret !== '') {
            $sigHeader = 'X-From-Signature: sha256=' . hash_hmac('sha256', $jsonBody, $secret);
        }

        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-From-Event' => $eventName,
        ];
        if ($sigHeader !== '') {
            $headers['X-From-Signature'] = 'sha256=' . hash_hmac('sha256', $jsonBody, (string) $secret);
        }

        $fetchRes = SsrfGuard::safeHttpFetch($url, [
            'method' => 'POST',
            'body' => $jsonBody,
            'headers' => $headers,
            'timeout' => 8,
            'max_bytes' => 65536,
            'allow_private' => $allowPrivateForTests,
            'retries' => 1,
        ]);

        Logger::info('webhook', 'Webhook alert dispatched', [
            'user_id' => $ownerUserId,
            'event' => $eventName,
            'host' => parse_url($url, PHP_URL_HOST),
            'signed' => $sigHeader !== '',
            'status_code' => $fetchRes['status_code'],
            'ok' => $fetchRes['ok'],
        ]);

        return [
            'sent' => $fetchRes['ok'],
            'status_code' => $fetchRes['status_code'],
            'error' => $fetchRes['error'],
        ];
    }

    /**
     * Check if alert cooldown has elapsed (prevents spamming repeated alerts).
     */
    public static function acquireCooldownSlot(int $userId, int $siteId, string $alertType, ?int $cooldownMinutes = null): bool
    {
        $minutes = $cooldownMinutes ?? (int) Config::get('monitoring.alert_cooldown_minutes', 30);
        $key = $userId . ':' . $siteId . ':' . $alertType;
        if (Cache::get('alert_cd', $key) !== null) {
            return false;
        }
        Cache::set('alert_cd', $key, ['sent_at' => Database::nowUtc()], max(60, $minutes * 60));
        return true;
    }

    /**
     * Notify tenant if SSL certificate is expiring soon (Premium feature: ssl_expiry_alert=true).
     *
     * @param array<string, mixed> $site
     */
    public static function notifySslExpiryIfNeeded(int $ownerUserId, array $site, int $daysRemaining): bool
    {
        $warnDays = (int) Config::get('monitoring.ssl_expiry_warn_days', 14);
        $user = Database::fetchOne('SELECT id, name, email, plan_code, is_admin FROM users WHERE id = ?', [$ownerUserId]);
        if ($user === null) {
            return false;
        }
        $plan = SubscriptionService::planForUserRow($user);
        if (empty($plan['ssl_expiry_alert'])) {
            return false;
        }
        if ($daysRemaining > $warnDays) {
            return false;
        }
        $siteId = (int) $site['id'];
        $domain = (string) $site['domain'];
        if (!self::acquireCooldownSlot($ownerUserId, $siteId, 'ssl_expiry', 1440)) {
            return false;
        }

        $title = $daysRemaining <= 0
            ? "Sertifikat TLS {$domain} Telah Kedaluwarsa"
            : "Sertifikat TLS {$domain} Akan Berakhir dalam {$daysRemaining} Hari";
        $msg = "Masa berlaku sertifikat SSL/TLS untuk {$domain} tinggal {$daysRemaining} hari. Segera perpanjang sertifikat agar pengunjung tidak melihat peringatan keamanan.";

        NotificationService::push($ownerUserId, $siteId, 'ssl_expiry', $daysRemaining <= 3 ? 'critical' : 'warning', $title, $msg);
        self::sendEmail((string) $user['email'], $title, "Halo {$user['name']},\n\n{$msg}\n\nSalam,\nFrom Analytics");
        self::sendWebhook($ownerUserId, 'ssl.expiring', [
            'site_id' => $siteId,
            'domain' => $domain,
            'days_remaining' => $daysRemaining,
        ]);
        return true;
    }
}
