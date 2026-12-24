<?php
declare(strict_types=1);

namespace From;

/** Query dashboard dari tabel roll-up harian (cepat & hemat LVE). */
final class Analytics
{
    public static function siteIdsForUser(int $userId, ?int $siteId = null): array
    {
        $owners = [$userId];
        $sessionOwners = $_SESSION['team_owner_ids'] ?? [];
        if (is_array($sessionOwners)) {
            foreach ($sessionOwners as $oid) {
                $oid = (int) $oid;
                if ($oid > 0 && !in_array($oid, $owners, true)) $owners[] = $oid;
            }
        }
        $sql = 'SELECT id FROM sites WHERE user_id IN (' . self::inClause($owners) . ') AND is_active = 1';
        $p = $owners;
        if ($siteId !== null && $siteId > 0) {
            $sql .= ' AND id = ?';
            $p[] = $siteId;
        }
        return array_map('intval', array_column(Database::all($sql, $p), 'id'));
    }

    public static function range(string $range, ?string $from = null, ?string $to = null, string $tz = 'Asia/Jakarta'): array
    {
        try {
            $zone = new \DateTimeZone($tz);
        } catch (\Throwable $e) {
            $zone = new \DateTimeZone('Asia/Jakarta');
        }
        $today = (new \DateTime('now', $zone))->format('Y-m-d');
        switch ($range) {
            case 'today':
                return [$today, $today];
            case '30d':
                return [(new \DateTime('-29 days', $zone))->format('Y-m-d'), $today];
            case 'custom':
                $f = self::validDate($from) ? $from : (new \DateTime('-6 days', $zone))->format('Y-m-d');
                $t = self::validDate($to) ? $to : $today;
                return $f <= $t ? [$f, $t] : [$t, $f];
            case '7d':
            default:
                return [(new \DateTime('-6 days', $zone))->format('Y-m-d'), $today];
        }
    }

    private static function validDate(?string $d): bool
    {
        return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
            && (bool) \DateTime::createFromFormat('Y-m-d', $d);
    }

    private static function inClause(array $ids): string
    {
        return implode(',', array_fill(0, max(1, count($ids)), '?'));
    }

    public static function summary(array $siteIds, string $from, string $to): array
    {
        $empty = ['pageviews' => 0, 'unique_visitors' => 0, 'sessions' => 0, 'bounces' => 0,
                  'total_duration_sec' => 0, 'bounce_rate' => 0.0, 'avg_duration_sec' => 0];
        if (!$siteIds) return $empty;
        $row = Database::one(
            'SELECT COALESCE(SUM(pageviews),0) pageviews, COALESCE(SUM(unique_visitors),0) unique_visitors,
                    COALESCE(SUM(sessions),0) sessions, COALESCE(SUM(bounces),0) bounces,
                    COALESCE(SUM(total_duration_sec),0) total_duration_sec
             FROM daily_site_stats WHERE site_id IN (' . self::inClause($siteIds) . ') AND stat_date BETWEEN ? AND ?',
            array_merge($siteIds, [$from, $to])
        );
        if (!$row) return $empty;
        $row['bounce_rate'] = $row['sessions'] > 0 ? round($row['bounces'] / $row['sessions'] * 100, 1) : 0.0;
        $row['avg_duration_sec'] = $row['sessions'] > 0 ? (int) round($row['total_duration_sec'] / $row['sessions']) : 0;
        return $row;
    }

    /** Pengunjung aktif = visitor_hash unik pada event 5 menit terakhir. */
    public static function realtime(array $siteIds): int
    {
        if (!$siteIds) return 0;
        return (int) Database::scalar(
            'SELECT COUNT(DISTINCT visitor_hash) FROM raw_events
             WHERE site_id IN (' . self::inClause($siteIds) . ')
               AND created_at >= ? AND event_type IN (\'pageview\',\'heartbeat\')',
            array_merge($siteIds, [gmdate('Y-m-d H:i:s', time() - 300)])
        );
    }

    public static function timeseries(array $siteIds, string $from, string $to): array
    {
        if (!$siteIds) return [];
        return Database::all(
            'SELECT stat_date, SUM(pageviews) pageviews, SUM(unique_visitors) unique_visitors, SUM(sessions) sessions
             FROM daily_site_stats WHERE site_id IN (' . self::inClause($siteIds) . ')
               AND stat_date BETWEEN ? AND ? GROUP BY stat_date ORDER BY stat_date ASC',
            array_merge($siteIds, [$from, $to])
        );
    }

    public static function dimensions(array $siteIds, string $from, string $to, string $dim, array $allowed, int $limit = 15): array
    {
        if (!$siteIds || !in_array($dim, $allowed, true)) return [];
        return Database::all(
            'SELECT dim_value, SUM(hits) hits, SUM(unique_visitors) unique_visitors
             FROM daily_dimension_stats
             WHERE site_id IN (' . self::inClause($siteIds) . ') AND stat_date BETWEEN ? AND ? AND dim_type = ?
             GROUP BY dim_value ORDER BY hits DESC LIMIT ' . max(1, min(100, $limit)),
            array_merge($siteIds, [$from, $to, $dim])
        );
    }

    /** 404/traffic hygiene dari data kunjungan (SEO Diagnostic Lite). */
    public static function notFoundPaths(array $siteIds, string $from, string $to, int $limit = 10): array
    {
        if (!$siteIds) return [];
        return Database::all(
            'SELECT dim_value AS http_status, SUM(hits) hits
             FROM daily_dimension_stats
             WHERE site_id IN (' . self::inClause($siteIds) . ')
               AND stat_date BETWEEN ? AND ? AND dim_type = \'http_status\' AND dim_value IN (\'404\',\'410\')
             GROUP BY dim_value ORDER BY hits DESC LIMIT ' . max(1, min(50, $limit)),
            array_merge($siteIds, [$from, $to])
        );
    }

    public static function fullData(array $user, array $query): array
    {
        $siteId = isset($query['site_id']) && $query['site_id'] !== '' ? (int) $query['site_id'] : null;
        $ids = self::siteIdsForUser((int) $user['id'], $siteId);
        if (!$ids) {
            api_error(404, 'Tidak ada domain aktif untuk akun ini.');
        }
        $tz = (string) (Database::scalar('SELECT timezone FROM sites WHERE id = ?', [$ids[0]]) ?: 'Asia/Jakarta');
        $range = (string) ($query['range'] ?? '7d');
        list($from, $to) = self::range($range, $query['from'] ?? null, $query['to'] ?? null, $tz);
        $allowed = Plans::dimensions((string) $user['plan_code']);
        $dim = (string) ($query['dim'] ?? 'path');
        if (!in_array($dim, $allowed, true)) {
            $dim = 'path';
        }
        return [
            'site_ids' => $ids,
            'site_id'  => $siteId,
            'range'    => $range,
            'from'     => $from,
            'to'       => $to,
            'tz'       => $tz,
            'allowed_dims' => $allowed,
            'dim'      => $dim,
            'summary'  => self::summary($ids, $from, $to),
            'realtime' => self::realtime($ids),
            'series'   => self::timeseries($ids, $from, $to),
            'dimension' => self::dimensions($ids, $from, $to, $dim, $allowed, 20),
        ];
    }
}
