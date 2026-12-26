<?php
declare(strict_types=1);

namespace From;

final class AuditLog
{
    public static function record(string $action, array $meta = [], ?int $userId = null): void
    {
        $uid = $userId ?? (int) ($_SESSION['user_id'] ?? 0);
        $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Database::insert('audit_logs', [
            'user_id'    => $uid > 0 ? $uid : null,
            'action'     => substr($action, 0, 80),
            'ip_address' => Security::auditIpHash(Security::clientIp()),
            'meta_json'  => $json === false ? null : substr($json, 0, 60000),
        ]);
    }
}
