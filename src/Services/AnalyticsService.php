<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Cache;
use From\Core\Database;

/**
 * Privacy-first multi-tenant analytics query engine.
 * Combines roll-up tables (daily_site_stats, daily_dimension_stats — Invariant #2)
 * with live today's raw_events and 5-minute real-time visitor counts, enforcing plan gates cleanly.
 */
final class AnalyticsService
{
    public static function rollupAllSites(int $lookbackDays = 14): array
    {
        return RollupService::rollupAllSites($lookbackDays);
    }

    /**
     * Resolve date range (startDate, endDate, days list) in site timezone, bounded by plan retention_days.
     * @return array{range: string, from: string, to: string, days: list<string>, retention_days: int, clamped: bool}
     */
    public static function resolveDateRange(string $range, ?string $fromInput, ?string $toInput, string $siteTimezone, int $retentionDays): array
    {
        $tz = self::safeTimezone($siteTimezone);
        $nowLocal = new \DateTimeImmutable('now', $tz);
        $todayStr = $nowLocal->format('Y-m-d');

        $maxDays = max(1, $retentionDays);
        $minAllowed = $nowLocal->modify('-' . ($maxDays - 1) . ' days')->format('Y-m-d');
        $clamped = false;

        if ($range === 'today') {
            $fromStr = $todayStr;
            $toStr = $todayStr;
        } elseif ($range === '30d') {
            $rawFrom = $nowLocal->modify('-29 days')->format('Y-m-d');
            $fromStr = $rawFrom < $minAllowed ? $minAllowed : $rawFrom;
            $toStr = $todayStr;
            $clamped = ($rawFrom < $minAllowed);
        } elseif ($range === 'custom' && $fromInput !== null && $toInput !== null) {
            $fromDt = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromInput, $tz);
            $toDt = \DateTimeImmutable::createFromFormat('!Y-m-d', $toInput, $tz);
            if ($fromDt === false || $toDt === false) {
                $fromStr = $nowLocal->modify('-6 days')->format('Y-m-d');
                $toStr = $todayStr;
                $range = '7d';
            } else {
                $fromStr = $fromDt->format('Y-m-d');
                $toStr = $toDt->format('Y-m-d');
                if ($fromStr > $toStr) {
                    [$fromStr, $toStr] = [$toStr, $fromStr];
                }
                if ($toStr > $todayStr) {
                    $toStr = $todayStr;
                }
                if ($fromStr < $minAllowed) {
                    $fromStr = $minAllowed;
                    $clamped = true;
                }
                if ($fromStr > $toStr) {
                    $fromStr = $toStr;
                }
            }
        } else {
            $range = '7d';
            $rawFrom = $nowLocal->modify('-6 days')->format('Y-m-d');
            $fromStr = $rawFrom < $minAllowed ? $minAllowed : $rawFrom;
            $toStr = $todayStr;
            $clamped = ($rawFrom < $minAllowed);
        }

        // Build ordered list of YYYY-MM-DD dates
        $days = [];
        $cur = new \DateTimeImmutable($fromStr, $tz);
        $end = new \DateTimeImmutable($toStr, $tz);
        $guard = 0;
        while ($cur <= $end && $guard < 740) {
            $days[] = $cur->format('Y-m-d');
            $cur = $cur->modify('+1 day');
            $guard++;
        }

        return [
            'range' => $range,
            'from' => $fromStr,
            'to' => $toStr,
            'days' => $days,
            'retention_days' => $maxDays,
            'clamped' => $clamped,
        ];
    }

    /**
     * Compute real-time active visitors within last 5 minutes (cached for 10s).
     * @return array{active_visitors: int, active_pageviews_5m: int, window_minutes: int}
     */
    public static function getRealtimeActiveVisitors(int $siteId): array
    {
        $cacheKey = 'site:' . $siteId;
        $cached = Cache::get('realtime', $cacheKey);
        if (is_array($cached) && isset($cached['active_visitors'])) {
            return $cached;
        }

        $sinceSql = Database::utcNowMinusSeconds(300);
        $row = Database::fetchOne(
            "SELECT
                COUNT(DISTINCT visitor_hash) AS active_visitors,
                SUM(CASE WHEN event_type = 'pageview' THEN 1 ELSE 0 END) AS active_pageviews
             FROM raw_events
             WHERE site_id = ? AND event_type IN ('pageview', 'heartbeat') AND created_at >= {$sinceSql}",
            [$siteId]
        );

        $data = [
            'active_visitors' => (int) ($row['active_visitors'] ?? 0),
            'active_pageviews_5m' => (int) ($row['active_pageviews'] ?? 0),
            'window_minutes' => 5,
        ];
        Cache::set('realtime', $cacheKey, $data, 10);
        return $data;
    }

    /**
     * Fetch full analytics payload for a site respecting plan feature gates.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public static function getSiteAnalytics(
        array $site,
        array $plan,
        string $range = '7d',
        ?string $fromInput = null,
        ?string $toInput = null
    ): array {
        $siteId = (int) $site['id'];
        $tzName = (string) ($site['timezone'] ?? 'Asia/Jakarta');
        $retentionDays = (int) ($plan['retention_days'] ?? 14);
        $resolved = self::resolveDateRange($range, $fromInput, $toInput, $tzName, $retentionDays);
        $days = $resolved['days'];

        $tz = self::safeTimezone($tzName);
        $todayLocal = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');

        // Fetch historical rollups from daily_site_stats for [from..to]
        $siteStatsMap = [];
        if ($days !== []) {
            $placeholders = implode(',', array_fill(0, count($days), '?'));
            $rows = Database::fetchAll(
                "SELECT stat_date, pageviews, unique_visitors, sessions, bounces, total_duration_sec
                 FROM daily_site_stats
                 WHERE site_id = ? AND stat_date IN ({$placeholders})",
                array_merge([$siteId], $days)
            );
            foreach ($rows as $r) {
                $siteStatsMap[(string) $r['stat_date']] = [
                    'pageviews' => (int) $r['pageviews'],
                    'unique_visitors' => (int) $r['unique_visitors'],
                    'sessions' => (int) $r['sessions'],
                    'bounces' => (int) $r['bounces'],
                    'total_duration_sec' => (int) $r['total_duration_sec'],
                ];
            }
        }

        // Compute live stats from raw_events for today (if today falls inside requested range)
        // Note: raw_events.created_at is stored in UTC; convert site-local day start/end to UTC window.
        $liveTodayHasRaw = false;
        if (in_array($todayLocal, $days, true)) {
            [$dayStartUtc, $dayEndUtc] = self::localDateToUtcBounds($todayLocal, $tz);
            $liveToday = self::computeRawStatsForUtcWindow($siteId, $dayStartUtc, $dayEndUtc);
            if ($liveToday['has_raw']) {
                $liveTodayHasRaw = true;
                $siteStatsMap[$todayLocal] = $liveToday['stats'];
            }
        }

        // Build daily trend & aggregate KPIs
        $trend = [];
        $totalPv = 0;
        $totalUv = 0;
        $totalSessions = 0;
        $totalBounces = 0;
        $totalDuration = 0;

        foreach ($days as $d) {
            $s = $siteStatsMap[$d] ?? [
                'pageviews' => 0,
                'unique_visitors' => 0,
                'sessions' => 0,
                'bounces' => 0,
                'total_duration_sec' => 0,
            ];
            $avgDurDay = $s['sessions'] > 0 ? (int) round($s['total_duration_sec'] / $s['sessions']) : 0;
            $trend[] = [
                'date' => $d,
                'pageviews' => $s['pageviews'],
                'unique_visitors' => $s['unique_visitors'],
                'sessions' => $s['sessions'],
                'bounces' => $s['bounces'],
                'avg_duration_sec' => $avgDurDay,
            ];
            $totalPv += $s['pageviews'];
            $totalUv += $s['unique_visitors'];
            $totalSessions += $s['sessions'];
            $totalBounces += $s['bounces'];
            $totalDuration += $s['total_duration_sec'];
        }

        // Bounce Rate (%) & Avg Active Duration (sec)
        $bounceRate = $totalSessions > 0 ? round(($totalBounces / $totalSessions) * 100, 1) : 0.0;
        $avgDuration = $totalSessions > 0 ? (int) round($totalDuration / $totalSessions) : 0;
        $realtime = self::getRealtimeActiveVisitors($siteId);

        // Merge dimensions from daily_dimension_stats (past days) + live raw_events (today)
        $allowedDims = is_array($plan['dimensions'] ?? null) ? $plan['dimensions'] : ['page', 'country', 'device', '404_path'];
        $hasStarterDims = in_array('referrer', $allowedDims, true);
        $hasCity = in_array('city', $allowedDims, true);
        $hasCustomEvents = !empty($plan['custom_events']);

        $requestedDimTypes = ['page', 'country', 'device', '404_path'];
        if ($hasStarterDims) {
            $requestedDimTypes = array_merge($requestedDimTypes, ['referrer', 'os', 'browser', 'utm_source', 'utm_medium', 'utm_campaign']);
        }
        if ($hasCity) {
            $requestedDimTypes[] = 'city';
        }
        if ($hasCustomEvents) {
            $requestedDimTypes[] = 'event';
        }

        $dimensions = self::fetchDimensionsForRange($siteId, $days, $todayLocal, $tz, $liveTodayHasRaw, $requestedDimTypes);

        // Sanitize privacy: never expose city/events on lower plans even if DB contains them
        if (!$hasCity) {
            $dimensions['city'] = [];
        }
        if (!$hasCustomEvents) {
            $dimensions['event'] = [];
        }
        if (!$hasStarterDims) {
            $dimensions['referrer'] = [];
            $dimensions['os'] = [];
            $dimensions['browser'] = [];
            $dimensions['utm_source'] = [];
            $dimensions['utm_medium'] = [];
            $dimensions['utm_campaign'] = [];
        }

        return [
            'site' => [
                'id' => $siteId,
                'name' => (string) $site['name'],
                'domain' => (string) $site['domain'],
                'site_key' => (string) $site['site_key'],
                'timezone' => $tzName,
                'is_active' => (int) $site['is_active'] === 1,
                'is_locked' => (int) $site['is_locked'] === 1,
            ],
            'plan' => [
                'code' => (string) $plan['code'],
                'name' => (string) $plan['name'],
                'retention_days' => $retentionDays,
            ],
            'range' => $resolved,
            'realtime' => $realtime,
            'kpis' => [
                'unique_visitors' => $totalUv,
                'pageviews' => $totalPv,
                'sessions' => $totalSessions,
                'bounce_rate' => $bounceRate,
                'avg_duration_sec' => $avgDuration,
                'total_duration_sec' => $totalDuration,
            ],
            'trend' => $trend,
            'dimensions' => $dimensions,
            'plan_gates' => [
                'starter_dimensions' => $hasStarterDims,
                'city' => $hasCity,
                'custom_events' => $hasCustomEvents,
                'export_csv' => !empty($plan['export_csv']),
                'export_xlsx' => !empty($plan['export_xlsx']),
                'share_link' => ((int) ($plan['max_share_links'] ?? 0)) > 0,
                'share_watermark' => !empty($plan['share_watermark']),
            ],
        ];
    }

    /**
     * Compute daily trend series only (helper for ExportService).
     * @param array<string, mixed> $site
     * @param array<string, mixed> $plan
     * @return list<array<string, mixed>>
     */
    public static function getDailyTrendForExport(array $site, array $plan, string $fromDate, string $toDate): array
    {
        $tzName = (string) ($site['timezone'] ?? 'Asia/Jakarta');
        $siteId = (int) $site['id'];
        $tz = self::safeTimezone($tzName);
        $todayLocal = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');

        $days = [];
        $cur = new \DateTimeImmutable($fromDate, $tz);
        $end = new \DateTimeImmutable($toDate, $tz);
        $guard = 0;
        while ($cur <= $end && $guard < 740) {
            $days[] = $cur->format('Y-m-d');
            $cur = $cur->modify('+1 day');
            $guard++;
        }
        if ($days === []) {
            return [];
        }

        $siteStatsMap = [];
        $placeholders = implode(',', array_fill(0, count($days), '?'));
        $rows = Database::fetchAll(
            "SELECT stat_date, pageviews, unique_visitors, sessions, bounces, total_duration_sec
             FROM daily_site_stats
             WHERE site_id = ? AND stat_date IN ({$placeholders})
             ORDER BY stat_date ASC",
            array_merge([$siteId], $days)
        );
        foreach ($rows as $r) {
            $siteStatsMap[(string) $r['stat_date']] = [
                'pageviews' => (int) $r['pageviews'],
                'unique_visitors' => (int) $r['unique_visitors'],
                'sessions' => (int) $r['sessions'],
                'bounces' => (int) $r['bounces'],
                'total_duration_sec' => (int) $r['total_duration_sec'],
            ];
        }
        if (in_array($todayLocal, $days, true)) {
            [$sUtc, $eUtc] = self::localDateToUtcBounds($todayLocal, $tz);
            $live = self::computeRawStatsForUtcWindow($siteId, $sUtc, $eUtc);
            if ($live['has_raw']) {
                $siteStatsMap[$todayLocal] = $live['stats'];
            }
        }

        $out = [];
        foreach ($days as $d) {
            $s = $siteStatsMap[$d] ?? ['pageviews' => 0, 'unique_visitors' => 0, 'sessions' => 0, 'bounces' => 0, 'total_duration_sec' => 0];
            $bounce = $s['sessions'] > 0 ? round(($s['bounces'] / $s['sessions']) * 100, 1) : 0.0;
            $avgDur = $s['sessions'] > 0 ? (int) round($s['total_duration_sec'] / $s['sessions']) : 0;
            $out[] = [
                'date' => $d,
                'unique_visitors' => $s['unique_visitors'],
                'pageviews' => $s['pageviews'],
                'sessions' => $s['sessions'],
                'bounce_rate' => $bounce,
                'avg_duration_sec' => $avgDur,
            ];
        }
        return $out;
    }

    /**
     * @return array{has_raw: bool, stats: array{pageviews: int, unique_visitors: int, sessions: int, bounces: int, total_duration_sec: int}}
     */
    private static function computeRawStatsForUtcWindow(int $siteId, string $startUtc, string $endUtc): array
    {
        $row = Database::fetchOne(
            "SELECT
                COUNT(*) AS raw_count,
                SUM(CASE WHEN event_type = 'pageview' THEN 1 ELSE 0 END) AS pageviews,
                COUNT(DISTINCT CASE WHEN event_type IN ('pageview', '404') THEN visitor_hash END) AS unique_visitors,
                COUNT(DISTINCT CASE WHEN event_type = 'pageview' THEN session_id END) AS sessions,
                COALESCE(SUM(CASE WHEN event_type IN ('pageview', 'heartbeat') THEN duration_sec ELSE 0 END), 0) AS total_duration_sec
             FROM raw_events
             WHERE site_id = ? AND created_at >= ? AND created_at < ?",
            [$siteId, $startUtc, $endUtc]
        );

        $rawCount = (int) ($row['raw_count'] ?? 0);
        if ($rawCount === 0) {
            return [
                'has_raw' => false,
                'stats' => ['pageviews' => 0, 'unique_visitors' => 0, 'sessions' => 0, 'bounces' => 0, 'total_duration_sec' => 0],
            ];
        }

        $bounces = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM (
                SELECT session_id
                FROM raw_events
                WHERE site_id = ? AND created_at >= ? AND created_at < ? AND event_type = 'pageview'
                GROUP BY session_id
                HAVING COUNT(*) = 1
             ) AS s",
            [$siteId, $startUtc, $endUtc]
        );

        return [
            'has_raw' => true,
            'stats' => [
                'pageviews' => (int) ($row['pageviews'] ?? 0),
                'unique_visitors' => (int) ($row['unique_visitors'] ?? 0),
                'sessions' => (int) ($row['sessions'] ?? 0),
                'bounces' => $bounces,
                'total_duration_sec' => (int) ($row['total_duration_sec'] ?? 0),
            ],
        ];
    }

    /**
     * @param list<string> $days
     * @param list<string> $dimTypes
     * @return array<string, list<array{value: string, hits: int, unique_visitors: int}>>
     */
    private static function fetchDimensionsForRange(
        int $siteId,
        array $days,
        string $todayLocal,
        \DateTimeZone $tz,
        bool $liveTodayHasRaw,
        array $dimTypes
    ): array {
        $result = [];
        foreach (['page', 'referrer', 'country', 'city', 'device', 'browser', 'os', 'utm_source', 'utm_medium', 'utm_campaign', 'event', '404_path'] as $dt) {
            $result[$dt] = [];
        }

        if ($days === [] || $dimTypes === []) {
            return $result;
        }

        $pastDays = array_values(array_filter($days, static fn(string $d): bool => !($liveTodayHasRaw && $d === $todayLocal)));
        $accumulated = [];

        if ($pastDays !== []) {
            $dayPh = implode(',', array_fill(0, count($pastDays), '?'));
            $typePh = implode(',', array_fill(0, count($dimTypes), '?'));
            $rows = Database::fetchAll(
                "SELECT dim_type, dim_value, SUM(hits) AS hits, SUM(unique_visitors) AS uniq
                 FROM daily_dimension_stats
                 WHERE site_id = ? AND dim_type IN ({$typePh}) AND stat_date IN ({$dayPh})
                 GROUP BY dim_type, dim_value",
                array_merge([$siteId], $dimTypes, $pastDays)
            );
            foreach ($rows as $r) {
                $dt = (string) $r['dim_type'];
                $val = (string) $r['dim_value'];
                $accumulated[$dt][$val] = [
                    'hits' => (int) $r['hits'],
                    'unique_visitors' => (int) $r['uniq'],
                ];
            }
        }

        if ($liveTodayHasRaw && in_array($todayLocal, $days, true)) {
            [$startUtc, $endUtc] = self::localDateToUtcBounds($todayLocal, $tz);
            $colMap = [
                'page' => ['path', "event_type = 'pageview'"],
                'referrer' => ['referrer_domain', "event_type = 'pageview'"],
                'country' => ['country_code', "event_type = 'pageview'"],
                'city' => ['city', "event_type = 'pageview' AND city != '' AND city != 'Unknown'"],
                'device' => ['device_type', "event_type = 'pageview'"],
                'browser' => ['browser', "event_type = 'pageview'"],
                'os' => ['os', "event_type = 'pageview'"],
                'utm_source' => ['utm_source', "event_type = 'pageview' AND utm_source IS NOT NULL AND utm_source != ''"],
                'utm_medium' => ['utm_medium', "event_type = 'pageview' AND utm_medium IS NOT NULL AND utm_medium != ''"],
                'utm_campaign' => ['utm_campaign', "event_type = 'pageview' AND utm_campaign IS NOT NULL AND utm_campaign != ''"],
                'event' => ['event_name', "event_type = 'custom' AND event_name IS NOT NULL AND event_name != ''"],
                '404_path' => ['path', "event_type = '404'"],
            ];

            foreach ($dimTypes as $dt) {
                if (!isset($colMap[$dt])) {
                    continue;
                }
                [$col, $cond] = $colMap[$dt];
                $rows = Database::fetchAll(
                    "SELECT {$col} AS dim_val, COUNT(*) AS hits, COUNT(DISTINCT visitor_hash) AS uniq
                     FROM raw_events
                     WHERE site_id = ? AND created_at >= ? AND created_at < ? AND {$cond}
                     GROUP BY {$col}",
                    [$siteId, $startUtc, $endUtc]
                );
                foreach ($rows as $r) {
                    $val = trim((string) ($r['dim_val'] ?? ''));
                    if ($val === '') {
                        continue;
                    }
                    if (!isset($accumulated[$dt][$val])) {
                        $accumulated[$dt][$val] = ['hits' => 0, 'unique_visitors' => 0];
                    }
                    $accumulated[$dt][$val]['hits'] += (int) $r['hits'];
                    $accumulated[$dt][$val]['unique_visitors'] += (int) $r['uniq'];
                }
            }
        }

        foreach ($accumulated as $dt => $items) {
            uasort($items, static fn(array $a, array $b): int => $b['hits'] <=> $a['hits']);
            $top = [];
            foreach (array_slice($items, 0, 15, true) as $val => $stat) {
                $top[] = [
                    'value' => (string) $val,
                    'hits' => (int) $stat['hits'],
                    'unique_visitors' => (int) $stat['unique_visitors'],
                ];
            }
            $result[$dt] = $top;
        }

        return $result;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function localDateToUtcBounds(string $dateYmd, \DateTimeZone $tz): array
    {
        $localStart = new \DateTimeImmutable($dateYmd . ' 00:00:00', $tz);
        $localEnd = $localStart->modify('+1 day');
        $utc = new \DateTimeZone('UTC');
        return [
            $localStart->setTimezone($utc)->format('Y-m-d H:i:s'),
            $localEnd->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    private static function safeTimezone(string $tzName): \DateTimeZone
    {
        try {
            return new \DateTimeZone($tzName !== '' ? $tzName : 'Asia/Jakarta');
        } catch (\Throwable) {
            return new \DateTimeZone('Asia/Jakarta');
        }
    }
}
