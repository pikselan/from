<?php
declare(strict_types=1);

namespace From;

/** Kuota bulanan, anti-boncos & grace period (Invariant 5). */
final class Usage
{
    public static function row(int $userId, string $period = ''): array
    {
        $period = $period ?: Database::month();
        $row = Database::one('SELECT * FROM usage_monthly WHERE user_id = ? AND period = ?', [$userId, $period]);
        if (!$row) {
            Database::q('INSERT IGNORE INTO usage_monthly (user_id, period) VALUES (?, ?)', [$userId, $period]);
            $row = Database::one('SELECT * FROM usage_monthly WHERE user_id = ? AND period = ?', [$userId, $period]);
        }
        return $row ?: ['user_id' => $userId, 'period' => $period, 'pageviews' => 0, 'custom_events' => 0, 'grace_until' => null, 'grace_notified_at' => null, 'paused_at' => null];
    }

    /**
     * Cek & konsumsi kuota secara atomik.
     * @return array{allowed:bool,reason?:string,grace_until?:?string}
     */
    public static function consume(int $userId, string $planCode, int $pageviews, int $customEvents = 0): array
    {
        $quota = (int) Plans::get($planCode)['monthly_pv'];
        $now = Database::now();
        $graceDays = max(2, min(3, (int) from_config()['grace_days']));
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $period = Database::month();
            Database::q('INSERT IGNORE INTO usage_monthly (user_id, period) VALUES (?, ?)', [$userId, $period]);
            $row = Database::one('SELECT * FROM usage_monthly WHERE user_id = ? AND period = ? FOR UPDATE', [$userId, $period]);
            if (!$row) {
                throw new \RuntimeException('Baris usage_monthly tidak ditemukan');
            }
            $graceUntil = $row['grace_until'];

            if ($graceUntil && strtotime($graceUntil . ' UTC') <= time()) {
                if (!$row['paused_at']) {
                    Database::q('UPDATE usage_monthly SET paused_at = ? WHERE id = ?', [$now, $row['id']]);
                    AuditLog::record('usage.paused', ['period' => $period, 'pageviews' => (int) $row['pageviews']], $userId);
                }
                $pdo->commit();
                return ['allowed' => false, 'reason' => 'quota_paused'];
            }
            if ($row['paused_at']) {
                $pdo->commit();
                return ['allowed' => false, 'reason' => 'quota_paused'];
            }

            $projected = (int) $row['pageviews'] + $pageviews;
            $newGrace = false;
            if ($projected > $quota && !$graceUntil) {
                $graceUntil = gmdate('Y-m-d H:i:s', time() + $graceDays * 86400);
                Database::q('UPDATE usage_monthly SET grace_until = ?, grace_notified_at = ? WHERE id = ?', [
                    $graceUntil, $now, $row['id'],
                ]);
                AuditLog::record('usage.grace_start', [
                    'period' => $period, 'quota' => $quota, 'grace_until' => $graceUntil,
                ], $userId);
                $newGrace = true;
            }
            Database::q('UPDATE usage_monthly SET pageviews = pageviews + ?, custom_events = custom_events + ? WHERE id = ?', [
                $pageviews, $customEvents, $row['id'],
            ]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($newGrace) {
            $u = Database::one('SELECT name, email FROM users WHERE id = ?', [$userId]);
            if ($u) {
                $html = Mailer::layout('Peringatan Kuota From', '<p>Halo ' . e($u['name']) . ',</p>'
                    . '<p>Pemakaian pageview bulan ini telah mencapai <strong>100%</strong> dari kuota paket Anda (' . number_format($quota) . ' pv).</p>'
                    . '<p>Pencatatan tetap berjalan selama <strong>grace period ' . $graceDays . ' hari</strong> hingga <strong>' . e($graceUntil) . ' UTC</strong>, lalu akan dijeda untuk mencegah boncos.</p>'
                    . '<p>Upgrade paket di dashboard agar analitik tetap aktif.</p>');
                Mailer::send($u['email'], 'Peringatan kuota pageview From', $html);
            }
        }
        return ['allowed' => true, 'grace_until' => $graceUntil];
    }

    /** Dipanggil saat downgrade: bila pemakaian bulan ini melebihi kuota baru, mulai grace period. */
    public static function syncAfterPlanChange(int $userId, string $newPlan): void
    {
        $row = self::row($userId);
        $quota = (int) Plans::get($newPlan)['monthly_pv'];
        if ((int) $row['pageviews'] <= $quota) {
            Database::q('UPDATE usage_monthly SET grace_until = NULL, paused_at = NULL WHERE id = ?', [$row['id']]);
            return;
        }
        if ((int) $row['pageviews'] > $quota && !$row['grace_until'] && !$row['paused_at']) {
            $graceDays = max(2, min(3, (int) from_config()['grace_days']));
            $until = gmdate('Y-m-d H:i:s', time() + $graceDays * 86400);
            Database::q('UPDATE usage_monthly SET grace_until = ?, grace_notified_at = ? WHERE id = ?', [
                $until, Database::now(), $row['id'],
            ]);
            AuditLog::record('usage.grace_start', ['reason' => 'downgrade', 'grace_until' => $until], $userId);
        }
    }
}
