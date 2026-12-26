<?php
/** From cron job: retensi pendek raw_events & cleanup aman LVE. */
declare(strict_types=1);

use From\Database;

$daysByPlan = ['free' => 7, 'starter' => 14, 'premium' => 30];
$deleted = 0;
foreach ($daysByPlan as $plan => $days) {
    $cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
    // Hapus per batch agar tidak mengunci tabel terlalu lama
    for ($i = 0; $i < 10; $i++) {
        $st = Database::q(
            'DELETE re FROM raw_events re JOIN sites s ON s.id = re.site_id JOIN users u ON u.id = s.user_id
             WHERE u.plan_code = ? AND re.created_at < ? LIMIT 500',
            [$plan, $cutoff]
        );
        $n = $st->rowCount();
        $deleted += (int) $n;
        if ($n < 500) break;
    }
}
$rollupRetention = ['free' => 14, 'starter' => 180, 'premium' => 730];
foreach ($rollupRetention as $plan => $days) {
    $cut = gmdate('Y-m-d', time() - $days * 86400);
    foreach (['daily_site_stats', 'daily_dimension_stats'] as $tbl) {
        for ($i = 0; $i < 4; $i++) {
            $st = Database::q(
                "DELETE t FROM `{$tbl}` t JOIN sites s ON s.id = t.site_id JOIN users u ON u.id = s.user_id
                 WHERE u.plan_code = ? AND t.stat_date < ? LIMIT 500",
                [$plan, $cut]
            );
            if ($st->rowCount() < 500) break;
        }
    }
}
Database::q('DELETE FROM uptime_checks WHERE checked_at < ? LIMIT 500', [gmdate('Y-m-d H:i:s', time() - 90 * 86400)]);
Database::q('DELETE FROM alert_deliveries WHERE sent_at < ? LIMIT 500', [gmdate('Y-m-d H:i:s', time() - 60 * 86400)]);
Database::q('DELETE FROM audit_logs WHERE created_at < ? LIMIT 500', [gmdate('Y-m-d H:i:s', time() - 180 * 86400)]);

// Rotasi log file harian (hemat inode: maks 14 file)
$logDir = from_config()['base_path'] . '/storage/logs';
if (is_dir($logDir)) {
    foreach (glob($logDir . '/from-*.log') ?: [] as $f) {
        if (filemtime($f) < time() - 14 * 86400) @unlink($f);
    }
}
return "retention: ~{$deleted} raw_events dihapus + cleanup log/checks";
