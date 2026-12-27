<?php

declare(strict_types=1);

namespace From\Core;

use PDO;
use PDOException;
use PDOStatement;

final class Database
{
    private static ?PDO $pdo = null;
    private static string $driver = 'sqlite';

    private static bool $migrationsChecked = false;

    public static function driver(): string
    {
        self::connect();
        return self::$driver;
    }

    public static function isMysql(): bool
    {
        return self::driver() === 'mysql';
    }

    public static function pdo(): PDO
    {
        return self::connect();
    }

    public static function connect(): PDO
    {
        if (self::$pdo !== null) {
            self::applyMigrations();
            return self::$pdo;
        }

        $driver = strtolower((string) Config::get('db.driver', 'sqlite'));
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if ($driver === 'mysql' && extension_loaded('pdo_mysql')) {
            $host = (string) Config::get('db.host', '127.0.0.1');
            $port = (int) Config::get('db.port', 3306);
            $name = (string) Config::get('db.name', 'from_analytics');
            $user = (string) Config::get('db.user', 'from_user');
            $pass = (string) Config::get('db.pass', '');
            $charset = (string) Config::get('db.charset', 'utf8mb4');

            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);
            try {
                self::$pdo = new PDO($dsn, $user, $pass, $options);
                self::$pdo->exec("SET time_zone = '+00:00'");
                self::$driver = 'mysql';
                return self::finishConnect();
            } catch (PDOException $e) {
                // Only auto-fallback in non-production or when DB_AUTO_FALLBACK is true
                if (Config::get('app.env') === 'production' && !getenv('DB_AUTO_FALLBACK_SQLITE')) {
                    throw $e;
                }
                Logger::warning('db', 'MySQL connection failed, falling back to SQLite', ['error' => $e->getMessage()]);
            }
        }

        $sqlitePath = (string) Config::get('db.sqlite_path', Config::get('app.storage_dir') . '/app.db');
        $dir = dirname($sqlitePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        self::$pdo = new PDO('sqlite:' . $sqlitePath, null, null, $options);
        self::$pdo->exec('PRAGMA foreign_keys = ON');
        self::$pdo->exec('PRAGMA busy_timeout = 5000');
        self::$pdo->exec('PRAGMA journal_mode = DELETE');
        self::$driver = 'sqlite';
        return self::finishConnect();
    }

    /**
     * Terapkan migrasi bertahap lalu kembalikan koneksi PDO.
     */
    private static function finishConnect(): PDO
    {
        self::applyMigrations();
        return self::$pdo;
    }

    private static function applyMigrations(): void
    {
        if (self::$migrationsChecked || self::$pdo === null) {
            return;
        }
        self::$migrationsChecked = true;
        try {
            Migrations::ensure(self::$pdo, self::$driver);
        } catch (\Throwable $e) {
            Logger::warning('db', 'Incremental migration skipped', ['error' => $e->getMessage()]);
        }
    }

    public static function ensureInitialized(): void
    {
        $pdo = self::connect();
        if (self::$driver === 'sqlite') {
            $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='users'");
            $exists = $stmt !== false && $stmt->fetchColumn() !== false;
            if (!$exists) {
                Migrator::migrateSqlite($pdo);
            }
        }
    }

    /**
     * Execute prepared statement and return PDOStatement.
     * @param array<int|string, mixed> $params
     */
    public static function query(string $sql, array $params = []): PDOStatement
    {
        self::ensureInitialized();
        $stmt = self::$pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public static function fetchOne(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public static function fetchAll(string $sql, array $params = []): array
    {
        $rows = self::query($sql, $params)->fetchAll();
        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public static function fetchValue(string $sql, array $params = []): mixed
    {
        return self::query($sql, $params)->fetchColumn();
    }

    /**
     * Execute write statement and return affected row count.
     * @param array<int|string, mixed> $params
     */
    public static function execute(string $sql, array $params = []): int
    {
        return self::query($sql, $params)->rowCount();
    }

    public static function lastInsertId(): int
    {
        return (int) self::pdo()->lastInsertId();
    }

    public static function beginTransaction(): void
    {
        self::pdo()->beginTransaction();
    }

    public static function commit(): void
    {
        self::pdo()->commit();
    }

    public static function rollBack(): void
    {
        if (self::pdo()->inTransaction()) {
            self::pdo()->rollBack();
        }
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public static function dateAddUtc(string $datetimeUtc, string $modifier): string
    {
        $ts = strtotime($datetimeUtc . ' UTC');
        if ($ts === false) {
            $ts = time();
        }
        $dt = new \DateTimeImmutable('@' . $ts);
        $modified = $dt->modify($modifier);
        return $modified ? $modified->format('Y-m-d H:i:s') : $datetimeUtc;
    }

    /**
     * SQL expression for UTC date YYYY-MM-DD grouping from a DATETIME column.
     */
    public static function utcDateExpr(string $column): string
    {
        if (self::isMysql()) {
            return "DATE(`{$column}`)";
        }
        return "substr({$column}, 1, 10)";
    }

    /**
     * SQL expression for datetime >= UTC (now - X seconds).
     */
    public static function utcNowMinusSeconds(int $seconds): string
    {
        if (self::isMysql()) {
            return "DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$seconds} SECOND)";
        }
        return "datetime('now', '-{$seconds} seconds')";
    }

    /**
     * SQL expression for datetime >= UTC (now - X days).
     */
    public static function utcNowMinusDays(int $days): string
    {
        if (self::isMysql()) {
            return "DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY)";
        }
        return "datetime('now', '-{$days} days')";
    }

    /**
     * Execute atomic upsert for daily_site_stats (MariaDB 10.11/MySQL 8 + SQLite 3 compatible).
     */
    public static function upsertDailySiteStats(
        int $siteId,
        string $statDate,
        int $pageviews,
        int $uniqueVisitors,
        int $sessions,
        int $bounces,
        int $totalDurationSec
    ): void {
        $now = self::nowUtc();
        if (self::isMysql()) {
            $sql = 'INSERT INTO daily_site_stats
                    (site_id, stat_date, pageviews, unique_visitors, sessions, bounces, total_duration_sec, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                    pageviews = VALUES(pageviews),
                    unique_visitors = VALUES(unique_visitors),
                    sessions = VALUES(sessions),
                    bounces = VALUES(bounces),
                    total_duration_sec = VALUES(total_duration_sec),
                    updated_at = VALUES(updated_at)';
        } else {
            $sql = 'INSERT INTO daily_site_stats
                    (site_id, stat_date, pageviews, unique_visitors, sessions, bounces, total_duration_sec, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ON CONFLICT(site_id, stat_date) DO UPDATE SET
                    pageviews = excluded.pageviews,
                    unique_visitors = excluded.unique_visitors,
                    sessions = excluded.sessions,
                    bounces = excluded.bounces,
                    total_duration_sec = excluded.total_duration_sec,
                    updated_at = excluded.updated_at';
        }
        self::execute($sql, [$siteId, $statDate, $pageviews, $uniqueVisitors, $sessions, $bounces, $totalDurationSec, $now]);
    }

    /**
     * Execute atomic upsert for daily_dimension_stats (MariaDB 10.11/MySQL 8 + SQLite 3 compatible).
     */
    public static function upsertDailyDimensionStat(
        int $siteId,
        string $statDate,
        string $dimType,
        string $dimValue,
        int $hits,
        int $uniqueVisitors
    ): void {
        $now = self::nowUtc();
        $safeVal = mb_substr($dimValue, 0, 250);
        if (self::isMysql()) {
            $sql = 'INSERT INTO daily_dimension_stats
                    (site_id, stat_date, dim_type, dim_value, hits, unique_visitors, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                    hits = VALUES(hits),
                    unique_visitors = VALUES(unique_visitors),
                    updated_at = VALUES(updated_at)';
        } else {
            $sql = 'INSERT INTO daily_dimension_stats
                    (site_id, stat_date, dim_type, dim_value, hits, unique_visitors, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                    ON CONFLICT(site_id, stat_date, dim_type, dim_value) DO UPDATE SET
                    hits = excluded.hits,
                    unique_visitors = excluded.unique_visitors,
                    updated_at = excluded.updated_at';
        }
        self::execute($sql, [$siteId, $statDate, $dimType, $safeVal, $hits, $uniqueVisitors, $now]);
    }

    /**
     * Execute atomic hit increment for rate_limits table (no small files on disk).
     */
    public static function hitRateLimitBucket(string $bucketKey, int $windowStart, int $expiresAt): int
    {
        if (self::isMysql()) {
            $sql = 'INSERT INTO rate_limits (bucket_key, window_start, hits, expires_at)
                    VALUES (?, ?, 1, ?)
                    ON DUPLICATE KEY UPDATE hits = hits + 1';
            self::execute($sql, [$bucketKey, $windowStart, $expiresAt]);
        } else {
            $sql = 'INSERT INTO rate_limits (bucket_key, window_start, hits, expires_at)
                    VALUES (?, ?, 1, ?)
                    ON CONFLICT(bucket_key, window_start) DO UPDATE SET hits = hits + 1';
            self::execute($sql, [$bucketKey, $windowStart, $expiresAt]);
        }
        return (int) self::fetchValue(
            'SELECT hits FROM rate_limits WHERE bucket_key = ? AND window_start = ?',
            [$bucketKey, $windowStart]
        );
    }

    /**
     * Reset singleton connection (useful in tests).
     */
    public static function reset(): void
    {
        self::$pdo = null;
    }
}
