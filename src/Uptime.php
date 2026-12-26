<?php
declare(strict_types=1);

namespace From;

/** Uptime & latency probe, consecutive failure threshold, insiden & alert cooldown. */
final class Uptime
{
    public static function probe(array $site): array
    {
        $sid = (int) $site['id'];
        $res = Security::httpProbe('https://' . $site['domain'] . '/', 'GET', [], ['total_timeout' => 8]);
        $threshold = max(2, min(10, (int) from_config()['uptime_fail_threshold']));
        $degradedMs = (int) from_config()['uptime_degraded_ms'];
        $latency = (int) $res['latency_ms'];
        $code = (int) $res['status'];
        $err = $res['error'];

        if ($code >= 200 && $code < 400 && $err === null) {
            $status = $latency > $degradedMs ? 'degraded' : 'up';
        } else {
            $status = 'down';
            if ($err === null) $err = 'HTTP ' . $code;
        }
        Database::insert('uptime_checks', [
            'site_id'      => $sid,
            'status'       => $status,
            'http_code'    => $code ?: null,
            'latency_ms'   => $latency,
            'error_message'=> $err !== null ? substr($err, 0, 250) : null,
        ]);

        $open = Database::one(
            'SELECT * FROM uptime_incidents WHERE site_id = ? AND resolved_at IS NULL ORDER BY id DESC LIMIT 1',
            [$sid]
        );
        $owner = Database::one('SELECT id, plan_code FROM users WHERE id = ?', [$site['user_id']]);
        $alertsOn = $owner && Plans::allows((string) $owner['plan_code'], 'uptime_alerts');

        if ($status === 'down') {
            if ($open) {
                $fails = (int) $open['consecutive_fails'] + 1;
                Database::q('UPDATE uptime_incidents SET consecutive_fails = ? WHERE id = ?', [$fails, $open['id']]);
                if ($alertsOn && $fails >= $threshold) {
                    Notifier::send((int) $owner['id'], 'uptime_down',
                        'From Alert: ' . $site['domain'] . ' DOWN',
                        "Domain {$site['domain']} gagal diakses ({$fails} kegagalan beruntun).\nError: {$err}\nWaktu: " . Database::now() . ' UTC',
                        $sid, ['domain' => $site['domain'], 'http_code' => $code, 'latency_ms' => $latency]);
                    Database::q('UPDATE uptime_incidents SET last_notified_at = ? WHERE id = ?', [Database::now(), $open['id']]);
                }
            } else {
                $incId = Database::insert('uptime_incidents', [
                    'site_id' => $sid, 'reason' => $err ? substr($err, 0, 250) : null, 'consecutive_fails' => 1,
                ]);
                if ($alertsOn && $threshold <= 1) {
                    Notifier::send((int) $owner['id'], 'uptime_down',
                        'From Alert: ' . $site['domain'] . ' DOWN',
                        "Domain {$site['domain']} gagal diakses.\nError: {$err}",
                        $sid, ['domain' => $site['domain']]);
                    Database::q('UPDATE uptime_incidents SET last_notified_at = ? WHERE id = ?', [Database::now(), $incId]);
                }
            }
        } elseif ($open) {
            Database::q('UPDATE uptime_incidents SET resolved_at = ? WHERE id = ?', [Database::now(), $open['id']]);
            if ($alertsOn && $open['last_notified_at']) {
                $dur = (int) round((time() - strtotime($open['started_at'] . ' UTC')) / 60);
                Notifier::send((int) $owner['id'], 'uptime_recovered',
                    'From Alert: ' . $site['domain'] . ' pulih',
                    "Domain {$site['domain']} kembali merespons HTTP {$code} ({$latency} ms) setelah {$dur} menit.",
                    $sid, ['domain' => $site['domain'], 'http_code' => $code, 'latency_ms' => $latency]);
            }
        }
        return ['status' => $status, 'http_code' => $code, 'latency_ms' => $latency, 'error' => $err];
    }

    /** Persentase uptime (up + degraded dianggap tersedia) dalam N hari. */
    public static function uptimePercent(int $siteId, int $days = 30): float
    {
        $since = gmdate('Y-m-d H:i:s', time() - max(1, min(365, $days)) * 86400);
        $row = Database::one(
            "SELECT COUNT(*) total, SUM(status <> 'down') ok FROM uptime_checks WHERE site_id = ? AND checked_at >= ?",
            [$siteId, $since]
        );
        if (!$row || (int) $row['total'] === 0) return 100.0;
        return round(((int) $row['ok'] / (int) $row['total']) * 100, 2);
    }
}
