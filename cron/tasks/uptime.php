<?php

declare(strict_types=1);

/**
 * Cron Task: Automated Uptime & Latency Monitoring (Starter & Premium plans).
 * Free plan has uptime_auto=false per spec (no auto uptime alerts).
 */

use From\Core\Database;
use From\Services\UptimeService;

return static function (array $options = []): array {
    $sites = Database::fetchAll(
        'SELECT s.*, u.plan_code, u.status AS user_status
         FROM sites s
         INNER JOIN users u ON u.id = s.user_id
         WHERE s.is_active = 1 AND s.is_locked = 0 AND s.uptime_enabled = 1 AND u.status = \'active\'
         ORDER BY s.id ASC LIMIT 100'
    );

    $probed = 0;
    $down = 0;
    foreach ($sites as $site) {
        $plan = \From\Core\Config::plan((string) ($site['plan_code'] ?? 'free'));
        if (empty($plan['uptime_auto'])) {
            continue;
        }
        $res = UptimeService::probeSite($site, $plan, false);
        $probed++;
        if ($res['status'] === 'down') {
            $down++;
        }
    }

    return [
        'module' => 'uptime',
        'probed' => $probed,
        'down_detected' => $down,
    ];
};
