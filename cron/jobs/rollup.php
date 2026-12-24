<?php
/**
 * From cron job: rollup raw_events -> daily_site_stats & daily_dimension_stats
 * Bertahap per site (cursor di cron_state), hanya menghitung ulang tanggal
 * yang belum ada / hari berjalan agar tetap ringan di bawah LVE.
 */
declare(strict_types=1);

use From\Database;

$batch = max(1, min(50, (int) ($ctx['batch'] ?? 20)));
$state = Database::one('SELECT cursor_id FROM cron_state WHERE job_name = ?', ['rollup']);
$cursor = (int) ($state['cursor_id'] ?? 0);
$retention = (int) from_config()['raw_retention_days'];
$cutoff = gmdate('Y-m-d H:i:s', time() - max(7, min(30, $retention)) * 86400);

$sites = Database::all(
    'SELECT id, timezone FROM sites WHERE id > ? ORDER BY id ASC LIMIT ?',
    [$cursor, $batch]
);
if (!$sites) {
    $maxId = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM sites');
    Database::q(
        'INSERT INTO cron_state (job_name, cursor_id, last_run_at) VALUES (?, 0, ?)
         ON DUPLICATE KEY UPDATE cursor_id = 0, last_run_at = VALUES(last_run_at)',
        ['rollup', Database::now()]
    );
    return 'rollup: wrap-around (maks id ' . $maxId . ')';
}

$dims = [
    'path'          => 'path',
    'referrer'      => 'referrer_domain',
    'country'       => 'country_code',
    'city'          => 'city',
    'device'        => 'device_type',
    'os'            => 'os',
    'browser'       => 'browser',
    'utm_source'    => 'utm_source',
    'utm_medium'    => 'utm_medium',
    'utm_campaign'  => 'utm_campaign',
    'event'         => 'event_name',
    'http_status'   => 'CAST(http_status AS CHAR)',
];
$dateExpr = function (string $offset): string {
    return "DATE(CONVERT_TZ(created_at, '+00:00', '" . $offset . "'))";
};
$processedDates = 0;
$processedSites = 0;
$budgetDates = max(10, $batch * 2); // batas aman LVE per invocation
$lastCompletedId = $cursor;

foreach ($sites as $site) {
    if ($processedDates >= $budgetDates) {
        break;
    }
    $sid = (int) $site['id'];
    try {
        $tz = new DateTimeZone((string) $site['timezone']);
    } catch (\Throwable $e) {
        $tz = new DateTimeZone('Asia/Jakarta');
    }
    $offset = (new DateTime('now', $tz))->format('P');
    $dex = $dateExpr($offset);

    // Tanggal yang punya event mentah dalam retensi
    $dates = array_column(Database::all(
        "SELECT DISTINCT {$dex} AS d FROM raw_events
         WHERE site_id = ? AND created_at >= ? ORDER BY d DESC LIMIT 31",
        [$sid, $cutoff]
    ), 'd');
    if (!$dates) {
        $lastCompletedId = $sid;
        continue;
    }

    // Tanggal lengkap yang sudah di-rollup tidak dihitung ulang; hari ini selalu dihitung ulang
    $existing = array_column(Database::all(
        'SELECT stat_date FROM daily_site_stats WHERE site_id = ?', [$sid]
    ), 'stat_date');
    $todayLocal = (new DateTime('now', $tz))->format('Y-m-d');
    $due = [];
    foreach ($dates as $d) {
        if ($d === $todayLocal || !in_array($d, $existing, true)) {
            $due[] = $d;
        }
    }
    if (!$due) {
        $lastCompletedId = $sid;
        continue;
    }

    foreach ($due as $d) {
        $startUtc = (new DateTime($d . ' 00:00:00', $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $endUtc   = (new DateTime($d . ' 23:59:59', $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $w = 'site_id = ? AND created_at >= ? AND created_at <= ?';
        $p = [$sid, $startUtc, $endUtc];

        $core = Database::one(
            "SELECT
                COALESCE(SUM(event_type = 'pageview'), 0) AS pageviews,
                COUNT(DISTINCT visitor_hash) AS unique_visitors,
                COUNT(DISTINCT CASE WHEN event_type = 'pageview' THEN session_id END) AS sessions
             FROM raw_events WHERE {$w}",
            $p
        );
        $sess = Database::all(
            "SELECT session_id,
                    SUM(event_type = 'pageview') AS pv,
                    MAX(duration_sec) AS dur
             FROM raw_events WHERE {$w} GROUP BY session_id",
            $p
        );
        $bounces = 0;
        $totalDur = 0;
        foreach ($sess as $s) {
            $totalDur += (int) $s['dur'];
            if ((int) $s['pv'] <= 1 && (int) $s['dur'] < 30) {
                $bounces++;
            }
        }
        Database::q(
            'INSERT INTO daily_site_stats (site_id, stat_date, pageviews, unique_visitors, sessions, bounces, total_duration_sec)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE pageviews = VALUES(pageviews), unique_visitors = VALUES(unique_visitors),
                 sessions = VALUES(sessions), bounces = VALUES(bounces), total_duration_sec = VALUES(total_duration_sec)',
            [$sid, $d, (int) $core['pageviews'], (int) $core['unique_visitors'], (int) $core['sessions'], $bounces, $totalDur]
        );

        // Hapus dimensi lama untuk tanggal ini lalu isi ulang dari event mentah
        Database::q('DELETE FROM daily_dimension_stats WHERE site_id = ? AND stat_date = ?', [$sid, $d]);
        foreach ($dims as $dimType => $col) {
            Database::q(
                "INSERT INTO daily_dimension_stats (site_id, stat_date, dim_type, dim_value, hits, unique_visitors)
                 SELECT ?, ?, ?, LEFT(COALESCE(NULLIF(CAST({$col} AS CHAR), ''), '(none)'), 191), COUNT(*), COUNT(DISTINCT visitor_hash)
                 FROM raw_events WHERE {$w} AND {$col} IS NOT NULL AND {$col} <> ''
                 GROUP BY LEFT(COALESCE(NULLIF(CAST({$col} AS CHAR), ''), '(none)'), 191)",
                array_merge([$sid, $d, $dimType], $p)
            );
        }
        $processedDates++;
        if ($processedDates >= $budgetDates) {
            break;
        }
    }
    $processedSites++;
}

$lastId = $lastCompletedId;
Database::q(
    'INSERT INTO cron_state (job_name, cursor_id, last_run_at) VALUES (?, ?, ?)
     ON DUPLICATE KEY UPDATE cursor_id = VALUES(cursor_id), last_run_at = VALUES(last_run_at)',
    ['rollup', $lastId, Database::now()]
);
return "rollup: {$processedSites} site, {$processedDates} tanggal (cursor {$lastId})";
