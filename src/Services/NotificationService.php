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
