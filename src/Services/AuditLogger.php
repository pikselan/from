<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Database;
use From\Core\Security;

final class AuditLogger
{
    /**
     * Record a critical security/account action in audit_logs.
     * IP is masked for privacy-first compliance.
     * @param array<string, mixed> $meta
     */
    public static function log(?int $userId, string $action, array $meta = []): void
    {
        $ip = Security::maskIp(Security::clientIp());
        $metaJson = $meta !== [] ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        try {
            Database::execute(
                'INSERT INTO audit_logs (user_id, action, ip_address, meta_json, created_at) VALUES (?, ?, ?, ?, ?)',
                [$userId, mb_substr($action, 0, 80), $ip, $metaJson, Database::nowUtc()]
            );
        } catch (\Throwable $e) {
            // Never crash main user flow on audit log write failure
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listForUser(int $userId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $rows = Database::fetchAll(
            "SELECT id, user_id, action, ip_address, meta_json, created_at
             FROM audit_logs
             WHERE user_id = ?
             ORDER BY id DESC
             LIMIT {$limit}",
            [$userId]
        );
        foreach ($rows as &$row) {
            $row['meta'] = !empty($row['meta_json']) ? json_decode((string) $row['meta_json'], true) : [];
        }
        unset($row);
        return $rows;
    }
}
