<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Database;

final class NotificationService
{
    public static function push(
        int $userId,
        ?int $siteId,
        string $type,
        string $severity,
        string $title,
        string $message
    ): void {
        try {
            Database::execute(
                'INSERT INTO notifications (user_id, site_id, type, severity, title, message, is_read, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 0, ?)',
                [$userId, $siteId, $type, $severity, mb_substr($title, 0, 160), $message, Database::nowUtc()]
            );
        } catch (\Throwable) {
            // Do not break main flow
        }
    }

    /**
     * Broadcast ke kanal eksternal (Slack / Telegram) bila dikonfigurasi di admin.
     * Kegagalan kanal tidak pernah menggagalkan alur utama.
     */
    public static function broadcast(string $title, string $message): void
    {
        $slack = trim((string) SettingsService::get('notifications.slack_webhook', ''));
        if ($slack !== '' && preg_match('#^https://hooks\.slack\.com/#', $slack) === 1) {
            self::post($slack, ['text' => '*' . $title . "*\n" . $message]);
        }

        $token = trim((string) SettingsService::get('notifications.telegram_bot_token', ''));
        $chatId = trim((string) SettingsService::get('notifications.telegram_chat_id', ''));
        if ($token !== '' && $chatId !== '') {
            self::post('https://api.telegram.org/bot' . $token . '/sendMessage', [
                'chat_id' => $chatId,
                'text' => $title . "\n" . $message,
                'disable_web_page_preview' => true,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function post(string $url, array $payload): void
    {
        try {
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/json\r\n",
                    'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'timeout' => 5,
                    'ignore_errors' => true,
                ],
            ]);
            @file_get_contents($url, false, $context);
        } catch (\Throwable) {
            // diamkan: notifikasi eksternal bersifat best-effort
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listForUser(int $userId, int $limit = 25): array
    {
        $limit = max(1, min(100, $limit));
        return Database::fetchAll(
            "SELECT id, user_id, site_id, type, severity, title, message, is_read, created_at
             FROM notifications
             WHERE user_id = ?
             ORDER BY id DESC
             LIMIT {$limit}",
            [$userId]
        );
    }

    public static function unreadCount(int $userId): int
    {
        return (int) Database::fetchValue(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0',
            [$userId]
        );
    }

    public static function markAllRead(int $userId): void
    {
        Database::execute('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$userId]);
    }
}
