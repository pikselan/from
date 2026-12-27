<?php

declare(strict_types=1);

namespace From\Core;

use PDO;

/**
 * Migrations — penambahan skema bertahap untuk database yang sudah berjalan.
 *
 * Skema penuh tetap ada di database/database.sql & database/schema_sqlite.sql untuk
 * instalasi baru. Kelas ini menjaga instalasi lama tetap kompatibel tanpa perlu
 * drop database: kolom/tabel yang belum ada ditambahkan secara idempoten.
 *
 * Dijalankan sekali per proses setelah koneksi PDO terbentuk, dengan penanda
 * versi di storage/cache sehingga request berikutnya tidak menyentuh DDL lagi.
 */
final class Migrations
{
    public const VERSION = 3;

    private const MARKER = '/cache/schema-version.txt';

    /**
     * @return list<string> daftar perubahan yang baru diterapkan
     */
    public static function ensure(PDO $pdo, string $driver): array
    {
        $marker = (string) Config::get('app.storage_dir') . self::MARKER;
        $expected = self::VERSION . ':' . $driver;
        if (is_file($marker) && trim((string) @file_get_contents($marker)) === $expected) {
            return [];
        }

        $applied = [];

        // 1. app_settings (konfigurasi antarmuka)
        if (!self::tableExists($pdo, $driver, 'app_settings')) {
            $pdo->exec(self::appSettingsDdl($driver));
            $applied[] = 'create:app_settings';
        }

        // 2. bot_hits (kunjungan crawler dicatat terpisah dari metrik pengunjung)
        if (!self::tableExists($pdo, $driver, 'bot_hits')) {
            $pdo->exec(self::botHitsDdl($driver));
            $applied[] = 'create:bot_hits';
        }

        // 3. raw_events: mesin pencari & kata kunci (laporan AWStats-style)
        $columns = [
            'search_engine' => 'VARCHAR(32) NULL',
            'search_query' => 'VARCHAR(191) NULL',
        ];
        $existing = self::columns($pdo, $driver, 'raw_events');
        foreach ($columns as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $pdo->exec('ALTER TABLE raw_events ADD COLUMN ' . self::quote($driver, $column) . ' ' . $definition);
                $applied[] = 'add:raw_events.' . $column;
            }
        }

        if (!is_dir(dirname($marker))) {
            @mkdir(dirname($marker), 0750, true);
        }
        @file_put_contents($marker, $expected);
        if ($applied !== []) {
            Logger::info('db', 'Applied incremental migrations', ['version' => self::VERSION, 'applied' => $applied]);
        }

        return $applied;
    }

    private static function tableExists(PDO $pdo, string $driver, string $table): bool
    {
        if ($driver === 'mysql') {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $stmt->execute([$table]);
            return (int) $stmt->fetchColumn() > 0;
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * @return list<string>
     */
    private static function columns(PDO $pdo, string $driver, string $table): array
    {
        if (!self::tableExists($pdo, $driver, $table)) {
            return [];
        }
        $columns = [];
        if ($driver === 'mysql') {
            $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . '`');
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                $columns[] = (string) ($row['Field'] ?? '');
            }
            return $columns;
        }
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $columns[] = (string) ($row['name'] ?? '');
        }
        return $columns;
    }

    private static function quote(string $driver, string $identifier): string
    {
        return $driver === 'mysql' ? '`' . $identifier . '`' : $identifier;
    }

    private static function botHitsDdl(string $driver): string
    {
        if ($driver === 'mysql') {
            return 'CREATE TABLE IF NOT EXISTS `bot_hits` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `site_id` BIGINT UNSIGNED NOT NULL,
                `bot_name` VARCHAR(64) NOT NULL DEFAULT \'Unknown bot\',
                `path` VARCHAR(191) NOT NULL DEFAULT \'/\',
                `country_code` CHAR(2) NOT NULL DEFAULT \'XX\',
                `user_agent_family` VARCHAR(64) NOT NULL DEFAULT \'Other\',
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_bot_hits_site_created` (`site_id`, `created_at`),
                KEY `idx_bot_hits_site_name` (`site_id`, `bot_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        }
        return 'CREATE TABLE IF NOT EXISTS bot_hits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            site_id INTEGER NOT NULL,
            bot_name TEXT NOT NULL DEFAULT \'Unknown bot\',
            path TEXT NOT NULL DEFAULT \'/\',
            country_code TEXT NOT NULL DEFAULT \'XX\',
            user_agent_family TEXT NOT NULL DEFAULT \'Other\',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )';
    }

    private static function appSettingsDdl(string $driver): string
    {
        if ($driver === 'mysql') {
            return 'CREATE TABLE IF NOT EXISTS `app_settings` (
                `setting_key` VARCHAR(96) NOT NULL,
                `setting_value` TEXT NULL,
                `is_secret` TINYINT(1) NOT NULL DEFAULT 0,
                `updated_by` BIGINT UNSIGNED NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        }
        return 'CREATE TABLE IF NOT EXISTS app_settings (
            setting_key TEXT PRIMARY KEY,
            setting_value TEXT,
            is_secret INTEGER NOT NULL DEFAULT 0,
            updated_by INTEGER,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )';
    }
}
