<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Cache;
use From\Core\Config;
use From\Core\Database;
use From\Core\Logger;
use From\Core\RateLimiter;

/**
 * Aggregates raw_events into daily_site_stats and daily_dimension_stats (Hard Invariant #2)
 * and enforces plan-based retention pruning for raw_events, rollup tables, cache, rate_limits,
 * and expired subscriptions.
 */
final class RollupService
{
    /**
     * Rollup recent days for all active sites (called by cron & seeder).
     * @return array{sites: int, dates: int, raw_pruned: int, stats_pruned: int}
     */
    public static function rollupAllSites(int $lookbackDays = 2): array
    {
        $sites = Database::fetchAll('SELECT id, user_id FROM sites ORDER BY id ASC');
        $dates = [];
        if ($lookbackDays <= 0) {
            $dateExpr = Database::utcDateExpr('created_at');
            $rows = Database::fetchAll("SELECT DISTINCT {$dateExpr} AS d FROM raw_events ORDER BY d ASC");
            foreach ($rows as $r) {
                if (!empty($r['d'])) {
                    $dates[] = (string) $r['d'];
                }
            }
        } else {
            for ($i = $lookbackDays; $i >= 0; $i--) {
                $dates[] = gmdate('Y-m-d', strtotime("-{$i} days"));
            }
        }

        $rolled = 0;
        foreach ($sites as $site) {
            $sid = (int) $site['id'];
            foreach ($dates as $d) {
                self::rollupSiteDate($sid, $d);
                $rolled++;
            }
            Cache::delete('realtime', 'site:' . $sid);
        }

        return [
            'sites' => count($sites),
            'dates' => $rolled,
            'raw_pruned' => 0,
            'stats_pruned' => 0,
        ];
    }

    /**
     * Rollup a specific site for a single UTC date (YYYY-MM-DD).
     * Safe and idempotent to run repeatedly.
     */
    public static function rollupSiteDate(int $siteId, string $statDate): void
    {
        $dateExpr = Database::utcDateExpr('created_at');

        // 1. Core daily metrics from raw_events for this site & date
        $totals = Database::fetchOne(
            "SELECT
                SUM(CASE WHEN event_type = 'pageview' THEN 1 ELSE 0 END) AS pageviews,
                COUNT(DISTINCT CASE WHEN event_type IN ('pageview', '404') THEN visitor_hash END) AS unique_visitors,
                COUNT(DISTINCT CASE WHEN event_type = 'pageview' THEN session_id END) AS sessions,
                COALESCE(SUM(CASE WHEN event_type IN ('pageview', 'heartbeat') THEN duration_sec ELSE 0 END), 0) AS total_duration_sec
             FROM raw_events
             WHERE site_id = ? AND {$dateExpr} = ?",
            [$siteId, $statDate]
        );

        if ($totals === null || ((int) ($totals['pageviews'] ?? 0)) === 0) {
            // Keep existing seeded/rolled stats if no raw_events exist for that historical day
            $hasRaw = (int) Database::fetchValue(
                "SELECT COUNT(*) FROM raw_events WHERE site_id = ? AND {$dateExpr} = ?",
                [$siteId, $statDate]
            );
            if ($hasRaw === 0) {
                return;
            }
        }

        $pageviews = (int) ($totals['pageviews'] ?? 0);
        $uniqueVisitors = (int) ($totals['unique_visitors'] ?? 0);
        $sessions = (int) ($totals['sessions'] ?? 0);
        $totalDuration = (int) ($totals['total_duration_sec'] ?? 0);

        // Compute bounces: sessions with exactly 1 pageview on this date
        $bounces = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM (
                SELECT session_id
                FROM raw_events
                WHERE site_id = ? AND {$dateExpr} = ? AND event_type = 'pageview'
                GROUP BY session_id
                HAVING COUNT(*) = 1
             ) AS s",
            [$siteId, $statDate]
        );

        Database::upsertDailySiteStats($siteId, $statDate, $pageviews, $uniqueVisitors, $sessions, $bounces, $totalDuration);

        // 2. Daily dimension rollups (page, referrer, country, city, device, browser, os, UTM, event, 404_path)
        $pvWhere = "site_id = ? AND {$dateExpr} = ? AND event_type = 'pageview'";

        self::rollupDimension($siteId, $statDate, 'page', 'path', $pvWhere, []);
        self::rollupDimension($siteId, $statDate, 'referrer', 'referrer_domain', $pvWhere, []);
        self::rollupDimension($siteId, $statDate, 'country', 'country_code', $pvWhere, []);
        self::rollupDimension($siteId, $statDate, 'city', 'city', $pvWhere . " AND city != '' AND city != 'Unknown'", []);
        self::rollupDimension($siteId, $statDate, 'device', 'device_type', $pvWhere, []);
        self::rollupDimension($siteId, $statDate, 'browser', 'browser', $pvWhere, []);
        self::rollupDimension($siteId, $statDate, 'os', 'os', $pvWhere, []);
        self::rollupDimension($siteId, $statDate, 'utm_source', 'utm_source', $pvWhere . " AND utm_source IS NOT NULL AND utm_source != ''", []);
        self::rollupDimension($siteId, $statDate, 'utm_medium', 'utm_medium', $pvWhere . " AND utm_medium IS NOT NULL AND utm_medium != ''", []);
        self::rollupDimension($siteId, $statDate, 'utm_campaign', 'utm_campaign', $pvWhere . " AND utm_campaign IS NOT NULL AND utm_campaign != ''", []);
        self::rollupDimension($siteId, $statDate, 'event', 'event_name', "site_id = ? AND {$dateExpr} = ? AND event_type = 'custom' AND event_name IS NOT NULL AND event_name != ''", []);
        self::rollupDimension($siteId, $statDate, '404_path', 'path', "site_id = ? AND {$dateExpr} = ? AND event_type = '404'", []);
    }

    /**
     * Prune expired raw_events and out-of-plan retention rollup rows.
     * Hard Invariant #2: raw_events kept short (7d Free / 30d Starter-Premium) while rollups obey retention_days.
     *
     * @return array{raw_deleted: int, site_stats_deleted: int, dim_stats_deleted: int}
     */
    public static function pruneOldData(): array
    {
        $sites = Database::fetchAll('SELECT id, user_id FROM sites');
        $rawDeleted = 0;
        $siteStatsDeleted = 0;
        $dimStatsDeleted = 0;

        foreach ($sites as $site) {
            $siteId = (int) $site['id'];
            $ownerId = (int) $site['user_id'];
            $user = Database::fetchOne('SELECT plan_code FROM users WHERE id = ?', [$ownerId]);
            $plan = Config::plan((string) ($user['plan_code'] ?? 'free'));

            $rawDays = max(7, (int) ($plan['raw_retention_days'] ?? 7));
            $rollupDays = max(14, (int) ($plan['retention_days'] ?? 14));

            $rawCutoff = gmdate('Y-m-d H:i:s', time() - ($rawDays * 86400));
            $statsCutoffDate = gmdate('Y-m-d', time() - ($rollupDays * 86400));

            $rawDeleted += Database::execute(
                'DELETE FROM raw_events WHERE site_id = ? AND created_at < ?',
                [$siteId, $rawCutoff]
            );
            $siteStatsDeleted += Database::execute(
                'DELETE FROM daily_site_stats WHERE site_id = ? AND stat_date < ?',
                [$siteId, $statsCutoffDate]
            );
            $dimStatsDeleted += Database::execute(
                'DELETE FROM daily_dimension_stats WHERE site_id = ? AND stat_date < ?',
                [$siteId, $statsCutoffDate]
            );
        }

        // Also prune orphaned raw_events older than 30 days globally
        $globalCutoff = gmdate('Y-m-d H:i:s', time() - (30 * 86400));
        $rawDeleted += Database::execute('DELETE FROM raw_events WHERE created_at < ?', [$globalCutoff]);

        return [
            'raw_deleted' => $rawDeleted,
            'site_stats_deleted' => $siteStatsDeleted,
            'dim_stats_deleted' => $dimStatsDeleted,
        ];
    }

    /**
     * Prune expired cache entries, rate_limits buckets, and rotate logs if oversized.
     * @return array{cache_pruned: int, rate_limits_pruned: int}
     */
    public static function pruneRuntimeArtifacts(): array
    {
        return [
            'cache_pruned' => Cache::pruneExpired(),
            'rate_limits_pruned' => RateLimiter::pruneExpired(),
        ];
    }

    private static function rollupDimension(
        int $siteId,
        string $statDate,
        string $dimType,
        string $column,
        string $whereSql,
        array $extraParams
    ): void {
        $sql = "SELECT {$column} AS dim_val, COUNT(*) AS hits, COUNT(DISTINCT visitor_hash) AS uniq
                FROM raw_events
                WHERE {$whereSql}
                GROUP BY {$column}
                ORDER BY hits DESC
                LIMIT 200";
        $params = array_merge([$siteId, $statDate], $extraParams);
        $rows = Database::fetchAll($sql, $params);
        foreach ($rows as $row) {
            $val = trim((string) ($row['dim_val'] ?? ''));
            if ($val === '') {
                continue;
            }
            Database::upsertDailyDimensionStat(
                $siteId,
                $statDate,
                $dimType,
                $val,
                (int) $row['hits'],
                (int) $row['uniq']
            );
        }
    }
}
