<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\Database;
use From\Core\I18n;

/**
 * ReportService — laporan bulanan bergaya AWStats yang dibangun dari data From sendiri.
 *
 * Semua angka berasal dari tabel mentah + rollup milik instalasi ini:
 *   raw_events (pageview/heartbeat/custom/404), daily_site_stats, daily_dimension_stats, bot_hits.
 *
 * Catatan privasi (Invariant #1): IP mentah tidak pernah disimpan, sehingga blok
 * "Hosts" menampilkan pengelompokan visitor hash harian yang dianonimkan, dan blok
 * "Authenticated users" memang tidak berlaku untuk analitik tanpa-login.
 */
final class ReportService
{
    public const TOP = 25;

    /**
     * @return array<string, mixed>
     */
    public static function build(int $siteId, int $year, int $month, string $planCode = 'free'): array
    {
        $year = max(2000, min(2100, $year));
        $month = max(1, min(12, $month));
        // Semua perhitungan tanggal memakai UTC eksplisit: zona waktu aplikasi bisa
        // Asia/Jakarta, dan strtotime()/gmdate() yang dicampur akan bergeser 7 jam.
        $utc = new \DateTimeZone('UTC');
        $startDt = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $utc);
        $start = $startDt->format('Y-m-d H:i:s');
        $end = $startDt->modify('+1 month')->format('Y-m-d H:i:s');
        $daysInMonth = (int) $startDt->format('t');

        // Pemanggil mengirim kode paket efektif (superadmin = "unlimited"), jadi retensi
        // dan gate fitur selalu mengikuti paket yang benar-benar berlaku.
        $plan = Config::plan($planCode);
        $retentionDays = (int) ($plan['raw_retention_days'] ?? 0);
        $planGates = [
            'hosts' => !empty($plan['advanced_dims']) || !empty($plan['api_key']) || $planCode !== 'free',
            'search' => $planCode !== 'free',
            'downloads' => $planCode !== 'free',
            'robots' => true,
        ];

        $summary = self::summary($siteId, $start, $end);
        $days = self::daysOfMonth($siteId, $start, $end, $daysInMonth);
        $hours = self::hours($siteId, $start, $end);
        $pages = self::pathRows($siteId, $start, $end);

        return [
            'period' => [
                'year' => $year,
                'month' => $month,
                'label' => self::monthLabel($month) . ' ' . $year,
                'start' => $start,
                'end' => $end,
                'days_in_month' => $daysInMonth,
                'retention_days' => $retentionDays,
            ],
            'summary' => $summary,
            'monthly_history' => self::monthlyHistory($siteId, $year, $month),
            'days_of_month' => $days,
            'days_of_week' => self::daysOfWeek($days),
            'hours' => $hours,
            'locales' => self::locales($siteId, $start, $end),
            'hosts' => $planGates['hosts'] ? self::hosts($siteId, $start, $end) : [],
            'authenticated_users' => self::authenticatedUsers(),
            'robots' => self::robots($siteId, $start, $end),
            'durations' => self::durations($siteId, $start, $end),
            'file_types' => $pages['file_types'],
            'downloads' => $planGates['downloads'] ? $pages['downloads'] : [],
            'pages_url' => array_slice($pages['pages'], 0, self::TOP),
            'os' => self::dimension($siteId, $start, $end, 'os'),
            'browsers' => self::dimension($siteId, $start, $end, 'browser'),
            'devices' => self::dimension($siteId, $start, $end, 'device_type'),
            'connect_from' => self::dimension($siteId, $start, $end, 'referrer_domain'),
            'search_engines' => $planGates['search'] ? self::searchEngines($siteId, $start, $end) : [],
            'search_keyphrases' => $planGates['search'] ? self::searchKeyphrases($siteId, $start, $end) : [],
            'search_keywords' => $planGates['search'] ? self::searchKeywords($siteId, $start, $end) : [],
            'http_status' => self::httpStatus($siteId, $start, $end),
            'plan_gates' => $planGates,
        ];
    }

    public static function monthLabel(int $month): string
    {
        $labels = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        return I18n::t($labels[$month - 1] ?? (string) $month);
    }

    /**
     * Daftar tahun yang punya data (untuk pemilih periode).
     * @return list<int>
     */
    public static function availableYears(int $siteId): array
    {
        $years = [];
        foreach (Database::fetchAll(
            'SELECT DISTINCT substr(created_at, 1, 4) AS y FROM raw_events WHERE site_id = ? ORDER BY y DESC',
            [$siteId]
        ) as $row) {
            $year = (int) $row['y'];
            if ($year >= 2000) {
                $years[] = $year;
            }
        }
        $current = (int) gmdate('Y');
        if (!in_array($current, $years, true)) {
            array_unshift($years, $current);
        }
        return array_values(array_unique($years));
    }

    /** @return array<string, int|string> */
    private static function summary(int $siteId, string $start, string $end): array
    {
        $row = Database::fetchOne(
            "SELECT COUNT(*) AS pv, COUNT(DISTINCT visitor_hash) AS uv, COUNT(DISTINCT session_id) AS sessions,
                    MIN(created_at) AS first_seen, MAX(created_at) AS last_seen
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = 'pageview'",
            [$siteId, $start, $end]
        ) ?? [];

        $durationTotal = (int) Database::fetchValue(
            "SELECT COALESCE(SUM(duration_sec), 0) FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = 'heartbeat'",
            [$siteId, $start, $end]
        );
        $notFound = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM raw_events WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = '404'",
            [$siteId, $start, $end]
        );
        $bots = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM bot_hits WHERE site_id = ? AND created_at >= ? AND created_at < ?',
            [$siteId, $start, $end]
        );
        $pageviews = (int) ($row['pv'] ?? 0);
        $sessions = (int) ($row['sessions'] ?? 0);
        $visitors = (int) ($row['uv'] ?? 0);

        return [
            'pageviews' => $pageviews,
            'unique_visitors' => $visitors,
            'sessions' => $sessions,
            'pages_per_session' => $sessions > 0 ? round($pageviews / $sessions, 2) : 0,
            'avg_duration_sec' => $sessions > 0 ? (int) round($durationTotal / $sessions) : 0,
            'not_found' => $notFound,
            'bots' => $bots,
            'first_seen' => (string) ($row['first_seen'] ?? '—'),
            'last_seen' => (string) ($row['last_seen'] ?? '—'),
        ];
    }

    /**
     * @return array<string, array<string, int|string>>
     */
    private static function daysOfMonth(int $siteId, string $start, string $end, int $daysInMonth): array
    {
        $rows = Database::fetchAll(
            "SELECT substr(created_at, 1, 10) AS d, COUNT(*) AS pv, COUNT(DISTINCT visitor_hash) AS uv, COUNT(DISTINCT session_id) AS ss
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = 'pageview'
             GROUP BY substr(created_at, 1, 10)",
            [$siteId, $start, $end]
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['d']] = [(int) $row['pv'], (int) $row['uv'], (int) $row['ss']];
        }
        $out = [];
        $utc = new \DateTimeZone('UTC');
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $date = sprintf('%s-%02d', substr($start, 0, 7), $day);
            [$pv, $uv, $ss] = $map[$date] ?? [0, 0, 0];
            $out[$date] = [
                'day' => $day,
                'weekday' => (int) (new \DateTimeImmutable($date, $utc))->format('N'),
                'pageviews' => $pv,
                'visitors' => $uv,
                'sessions' => $ss,
            ];
        }
        return $out;
    }

    /**
     * @param array<string, array<string, int|string>> $days
     * @return list<array{weekday: string, pageviews: int, visitors: int}>
     */
    private static function daysOfWeek(array $days): array
    {
        $labels = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
        $totals = [];
        foreach ($labels as $index => $label) {
            $totals[$index] = ['weekday' => I18n::t($label), 'pageviews' => 0, 'visitors' => 0];
        }
        foreach ($days as $day) {
            $index = (int) $day['weekday'];
            $totals[$index]['pageviews'] += (int) $day['pageviews'];
            $totals[$index]['visitors'] += (int) $day['visitors'];
        }
        return array_values($totals);
    }

    /**
     * @return list<array{hour: int, pageviews: int, visitors: int}>
     */
    private static function hours(int $siteId, string $start, string $end): array
    {
        $hourExpr = Database::driver() === 'mysql'
            ? 'HOUR(created_at)'
            : "CAST(strftime('%H', created_at) AS INTEGER)";
        $rows = Database::fetchAll(
            "SELECT " . $hourExpr . " AS h, COUNT(*) AS pv, COUNT(DISTINCT visitor_hash) AS uv
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = 'pageview'
             GROUP BY " . $hourExpr,
            [$siteId, $start, $end]
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['h']] = [(int) $row['pv'], (int) $row['uv']];
        }
        $out = [];
        for ($hour = 0; $hour < 24; $hour++) {
            [$pv, $uv] = $map[$hour] ?? [0, 0];
            $out[] = ['hour' => $hour, 'pageviews' => $pv, 'visitors' => $uv];
        }
        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function monthlyHistory(int $siteId, int $year, int $month): array
    {
        $utc = new \DateTimeZone('UTC');
        $monthStart = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $utc);
        $endMonthTs = (int) $monthStart->modify('+1 month')->getTimestamp();
        $startTs = (int) $monthStart->modify('-11 months')->getTimestamp();
        $rows = Database::fetchAll(
            'SELECT substr(stat_date, 1, 7) AS ym, SUM(pageviews) AS pv, SUM(unique_visitors) AS uv, SUM(sessions) AS ss
             FROM daily_site_stats
             WHERE site_id = ? AND stat_date >= ? AND stat_date < ?
             GROUP BY substr(stat_date, 1, 7)',
            [$siteId, gmdate('Y-m-d', $startTs), gmdate('Y-m-d', $endMonthTs)]
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['ym']] = [(int) $row['pv'], (int) $row['uv'], (int) $row['ss']];
        }
        $out = [];
        for ($i = 0; $i < 12; $i++) {
            $cursor = $monthStart->modify(sprintf('-%d months', 11 - $i));
            $ym = $cursor->format('Y-m');
            [$pv, $uv, $ss] = $map[$ym] ?? [0, 0, 0];
            $out[] = [
                'ym' => $ym,
                'label' => self::monthLabel((int) $cursor->format('n')) . ' ' . $cursor->format('Y'),
                'pageviews' => $pv,
                'visitors' => $uv,
                'sessions' => $ss,
            ];
        }
        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function locales(int $siteId, string $start, string $end): array
    {
        return Database::fetchAll(
            "SELECT country_code AS code, COUNT(*) AS hits, COUNT(DISTINCT visitor_hash) AS visitors
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = 'pageview'
             GROUP BY country_code
             ORDER BY hits DESC, code ASC
             LIMIT " . self::TOP,
            [$siteId, $start, $end]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function hosts(int $siteId, string $start, string $end): array
    {
        return Database::fetchAll(
            "SELECT visitor_hash, COUNT(*) AS hits, COUNT(DISTINCT session_id) AS sessions,
                    MIN(created_at) AS first_seen, MAX(created_at) AS last_seen
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ?
             GROUP BY visitor_hash
             ORDER BY hits DESC
             LIMIT " . self::TOP,
            [$siteId, $start, $end]
        );
    }

    /**
     * Blok sengaja kosong: From tidak pernah menyimpan identitas login pengunjung.
     * @return list<array<string, mixed>>
     */
    private static function authenticatedUsers(): array
    {
        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function robots(int $siteId, string $start, string $end): array
    {
        return Database::fetchAll(
            'SELECT bot_name, COUNT(*) AS hits, COUNT(DISTINCT path) AS pages, MAX(created_at) AS last_seen
             FROM bot_hits
             WHERE site_id = ? AND created_at >= ? AND created_at < ?
             GROUP BY bot_name
             ORDER BY hits DESC
             LIMIT ' . self::TOP,
            [$siteId, $start, $end]
        );
    }

    /**
     * @return list<array{label: string, sessions: int, percent: float}>
     */
    private static function durations(int $siteId, string $start, string $end): array
    {
        $rows = Database::fetchAll(
            "SELECT session_id, SUM(duration_sec) AS total
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = 'heartbeat'
             GROUP BY session_id",
            [$siteId, $start, $end]
        );
        $buckets = [
            '0–10 detik' => 0,
            '11–30 detik' => 0,
            '31–60 detik' => 0,
            '1–3 menit' => 0,
            '3–10 menit' => 0,
            '> 10 menit' => 0,
        ];
        foreach ($rows as $row) {
            $total = (int) $row['total'];
            if ($total <= 10) {
                $buckets['0–10 detik']++;
            } elseif ($total <= 30) {
                $buckets['11–30 detik']++;
            } elseif ($total <= 60) {
                $buckets['31–60 detik']++;
            } elseif ($total <= 180) {
                $buckets['1–3 menit']++;
            } elseif ($total <= 600) {
                $buckets['3–10 menit']++;
            } else {
                $buckets['> 10 menit']++;
            }
        }
        $totalSessions = max(1, array_sum($buckets));
        $out = [];
        foreach ($buckets as $label => $count) {
            $out[] = ['label' => $label, 'sessions' => $count, 'percent' => round(($count / $totalSessions) * 100, 1)];
        }
        return $out;
    }

    /**
     * Satu query path dipakai untuk Pages-URL, File type, dan Downloads.
     * @return array{pages: list<array<string, mixed>>, file_types: list<array<string, mixed>>, downloads: list<array<string, mixed>>}
     */
    private static function pathRows(int $siteId, string $start, string $end): array
    {
        $rows = Database::fetchAll(
            "SELECT path, COUNT(*) AS hits, COUNT(DISTINCT visitor_hash) AS visitors
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = 'pageview'
             GROUP BY path
             ORDER BY hits DESC
             LIMIT 2000",
            [$siteId, $start, $end]
        );

        $downloadExt = ['zip', 'rar', '7z', 'tar', 'gz', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv',
            'mp3', 'mp4', 'avi', 'mkv', 'mov', 'wav', 'flac', 'exe', 'msi', 'dmg', 'apk', 'iso', 'epub', 'dll', 'bin'];

        $pages = [];
        $downloads = [];
        $typeTotals = [];
        foreach ($rows as $row) {
            $path = (string) $row['path'];
            $hits = (int) $row['hits'];
            $clean = parse_url($path, PHP_URL_PATH) ?? $path;
            $ext = strtolower((string) pathinfo((string) $clean, PATHINFO_EXTENSION));
            $type = $ext !== '' ? $ext : 'html';
            $typeTotals[$type] = ($typeTotals[$type] ?? 0) + $hits;

            $pages[] = ['path' => $path, 'hits' => $hits, 'visitors' => (int) $row['visitors'], 'type' => $type];
            if (in_array($ext, $downloadExt, true)) {
                $downloads[] = ['path' => $path, 'hits' => $hits, 'type' => $ext];
            }
        }
        arsort($typeTotals);
        $fileTypes = [];
        foreach (array_slice($typeTotals, 0, self::TOP, true) as $type => $hits) {
            $fileTypes[] = ['type' => (string) $type, 'hits' => (int) $hits];
        }
        usort($downloads, static fn(array $a, array $b): int => $b['hits'] <=> $a['hits']);

        return ['pages' => $pages, 'file_types' => $fileTypes, 'downloads' => array_slice($downloads, 0, self::TOP)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function dimension(int $siteId, string $start, string $end, string $column): array
    {
        if (!in_array($column, ['os', 'browser', 'device_type', 'referrer_domain'], true)) {
            return [];
        }
        return Database::fetchAll(
            'SELECT ' . $column . ' AS label, COUNT(*) AS hits, COUNT(DISTINCT visitor_hash) AS visitors
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = \'pageview\'
             GROUP BY ' . $column . '
             ORDER BY hits DESC, label ASC
             LIMIT ' . self::TOP,
            [$siteId, $start, $end]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function searchEngines(int $siteId, string $start, string $end): array
    {
        return Database::fetchAll(
            "SELECT search_engine AS label, COUNT(*) AS hits, COUNT(DISTINCT visitor_hash) AS visitors
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND search_engine IS NOT NULL AND event_type = 'pageview'
             GROUP BY search_engine
             ORDER BY hits DESC
             LIMIT " . self::TOP,
            [$siteId, $start, $end]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function searchKeyphrases(int $siteId, string $start, string $end): array
    {
        return Database::fetchAll(
            "SELECT search_query AS phrase, search_engine AS engine, COUNT(*) AS hits
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND search_query IS NOT NULL AND search_query <> '' AND event_type = 'pageview'
             GROUP BY search_query, search_engine
             ORDER BY hits DESC
             LIMIT " . self::TOP,
            [$siteId, $start, $end]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function searchKeywords(int $siteId, string $start, string $end): array
    {
        $rows = Database::fetchAll(
            "SELECT search_query, COUNT(*) AS hits
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ? AND search_query IS NOT NULL AND search_query <> '' AND event_type = 'pageview'
             GROUP BY search_query
             ORDER BY hits DESC
             LIMIT 200",
            [$siteId, $start, $end]
        );
        $words = [];
        $stop = ['dan', 'yang', 'untuk', 'dengan', 'the', 'and', 'for', 'with', 'of', 'in', 'on', 'to', 'a', 'an', 'di', 'ke', 'dari', 'ini', 'itu', 'atau'];
        foreach ($rows as $row) {
            $hits = (int) $row['hits'];
            $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $row['search_query'])) ?: [];
            foreach (array_unique($tokens) as $token) {
                if ($token === '' || mb_strlen($token) < 3 || in_array($token, $stop, true)) {
                    continue;
                }
                $words[$token] = ($words[$token] ?? 0) + $hits;
            }
        }
        arsort($words);
        $out = [];
        foreach (array_slice($words, 0, self::TOP, true) as $word => $hits) {
            $out[] = ['keyword' => (string) $word, 'hits' => (int) $hits];
        }
        return $out;
    }

    /**
     * @return list<array{status: int, hits: int, label: string}>
     */
    private static function httpStatus(int $siteId, string $start, string $end): array
    {
        $rows = Database::fetchAll(
            'SELECT event_type, COUNT(*) AS hits
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ?
             GROUP BY event_type',
            [$siteId, $start, $end]
        );
        $map = [];
        $labels = [
            'pageview' => [200, '200 OK'],
            'custom' => [200, '200 OK (custom event)'],
            '404' => [404, '404 Not Found'],
            'heartbeat' => [200, '200 OK (heartbeat)'],
        ];
        foreach ($rows as $row) {
            $type = (string) $row['event_type'];
            [$status, $label] = $labels[$type] ?? [0, I18n::t('Other')];
            $map[$status] = $map[$status] ?? ['status' => $status, 'hits' => 0, 'label' => $label];
            $map[$status]['hits'] += (int) $row['hits'];
        }
        ksort($map);
        return array_values($map);
    }
}
