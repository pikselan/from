<?php

declare(strict_types=1);

/**
 * Cron Task: Periodic Analytics Digest (Daily for Premium, Weekly for Starter & Premium).
 */

use From\Core\Database;
use From\Services\AlertService;
use From\Services\NotificationService;

return static function (array $options = []): array {
    $users = Database::fetchAll(
        'SELECT id, name, email, plan_code, digest_frequency FROM users WHERE status = \'active\' AND digest_frequency IN (\'daily\', \'weekly\') LIMIT 100'
    );

    $sent = 0;
    $todayUtc = gmdate('Y-m-d');
    $isMonday = ((int) gmdate('N')) === 1;

    foreach ($users as $u) {
        $uid = (int) $u['id'];
        $freq = (string) $u['digest_frequency'];
        if ($freq === 'weekly' && !$isMonday && empty($options['force'])) {
            continue;
        }

        $plan = \From\Core\Config::plan((string) $u['plan_code']);
        $allowed = is_array($plan['digest_options'] ?? null) ? $plan['digest_options'] : ['none'];
        if (!in_array($freq, $allowed, true)) {
            continue;
        }

        // Cooldown check via cron_state-like notification dedupe (1 digest per day)
        $existingToday = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = ? AND substr(created_at, 1, 10) = ?',
            [$uid, 'digest_' . $freq, $todayUtc]
        );
        if ($existingToday > 0 && empty($options['force'])) {
            continue;
        }

        $days = $freq === 'daily' ? 1 : 7;
        $fromDate = gmdate('Y-m-d', strtotime("-{$days} days"));
        $agg = Database::fetchOne(
            'SELECT COALESCE(SUM(d.pageviews), 0) AS pv, COALESCE(SUM(d.unique_visitors), 0) AS uv
             FROM daily_site_stats d
             INNER JOIN sites s ON s.id = d.site_id
             WHERE s.user_id = ? AND d.stat_date >= ?',
            [$uid, $fromDate]
        );
        $pv = (int) ($agg['pv'] ?? 0);
        $uv = (int) ($agg['uv'] ?? 0);

        $label = $freq === 'daily' ? 'Harian' : 'Mingguan';
        $title = "Ringkasan Analitik {$label} From";
        $msg = "Total {$days} hari terakhir: " . number_format($pv) . " pageviews dan " . number_format($uv) . " unique visitors.";

        NotificationService::push($uid, null, 'digest_' . $freq, 'info', $title, $msg);
        AlertService::sendEmail((string) $u['email'], $title, "Halo {$u['name']},\n\n{$msg}\n\nLihat detail lengkap di dashboard From.\n");
        $sent++;
    }

    return [
        'module' => 'digest',
        'digests_sent' => $sent,
    ];
};
