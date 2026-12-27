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
    public const VERSION = 5;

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

        // 4. Tabel batch lanjutan: email, 2FA, alert rules, anotasi, goal, web vitals
        foreach (self::extraTables($driver) as $table => $ddl) {
            if (!self::tableExists($pdo, $driver, $table)) {
                $pdo->exec($ddl);
                $applied[] = 'create:' . $table;
            }
        }

        // 5. users: verifikasi email, TOTP 2FA, epoch sesi (cabut semua perangkat),
        //    dan penanda uji coba sekali pakai (trial_used_at).
        $userColumns = [
            'email_verified_at' => $driver === 'mysql' ? 'DATETIME NULL' : 'TEXT NULL',
            'totp_secret' => 'VARCHAR(191) NULL',
            'totp_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'session_epoch' => 'INTEGER NOT NULL DEFAULT 0',
            // VERSION 5: satu kali uji coba paket berbayar per akun.
            'trial_used_at' => $driver === 'mysql' ? 'DATETIME NULL' : 'TEXT NULL',
        ];
        $existingUserColumns = self::columns($pdo, $driver, 'users');
        foreach ($userColumns as $column => $definition) {
            if (!in_array($column, $existingUserColumns, true)) {
                $pdo->exec('ALTER TABLE ' . self::quote($driver, 'users') . ' ADD COLUMN ' . self::quote($driver, $column) . ' ' . $definition);
                $applied[] = 'add:users.' . $column;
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

    /**
     * DDL tabel tambahan (VERSION 4) untuk kedua driver.
     *
     * @return array<string, string>
     */
    private static function extraTables(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'email_outbox' => 'CREATE TABLE IF NOT EXISTS `email_outbox` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `to_email` VARCHAR(191) NOT NULL,
                    `subject` VARCHAR(255) NOT NULL,
                    `body` MEDIUMTEXT NOT NULL,
                    `transport` VARCHAR(16) NOT NULL DEFAULT \'log\',
                    `status` VARCHAR(16) NOT NULL DEFAULT \'queued\',
                    `attempts` INT NOT NULL DEFAULT 0,
                    `last_error` TEXT NULL,
                    `sent_at` DATETIME NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_outbox_status` (`status`, `created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'email_verifications' => 'CREATE TABLE IF NOT EXISTS `email_verifications` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` BIGINT UNSIGNED NOT NULL,
                    `token_hash` CHAR(64) NOT NULL,
                    `expires_at` DATETIME NOT NULL,
                    `used_at` DATETIME NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_email_verif_token` (`token_hash`),
                    KEY `idx_email_verif_user` (`user_id`, `expires_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'alert_rules' => 'CREATE TABLE IF NOT EXISTS `alert_rules` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `site_id` BIGINT UNSIGNED NOT NULL,
                    `user_id` BIGINT UNSIGNED NOT NULL,
                    `rule_type` VARCHAR(32) NOT NULL,
                    `threshold` DECIMAL(10,2) NOT NULL DEFAULT 0,
                    `window_minutes` INT NOT NULL DEFAULT 60,
                    `channel` VARCHAR(16) NOT NULL DEFAULT \'email\',
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `last_triggered_at` DATETIME NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_alert_rules_site` (`site_id`, `is_active`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'annotations' => 'CREATE TABLE IF NOT EXISTS `annotations` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `site_id` BIGINT UNSIGNED NOT NULL,
                    `user_id` BIGINT UNSIGNED NOT NULL,
                    `label` VARCHAR(160) NOT NULL,
                    `category` VARCHAR(24) NOT NULL DEFAULT \'note\',
                    `happened_on` DATE NOT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_annotations_site` (`site_id`, `happened_on`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'goals' => 'CREATE TABLE IF NOT EXISTS `goals` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `site_id` BIGINT UNSIGNED NOT NULL,
                    `name` VARCHAR(120) NOT NULL,
                    `match_type` VARCHAR(16) NOT NULL DEFAULT \'path\',
                    `match_value` VARCHAR(191) NOT NULL,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_goals_site` (`site_id`, `is_active`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'web_vitals' => 'CREATE TABLE IF NOT EXISTS `web_vitals` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `site_id` BIGINT UNSIGNED NOT NULL,
                    `metric` VARCHAR(16) NOT NULL,
                    `value` DECIMAL(10,2) NOT NULL,
                    `rating` VARCHAR(16) NOT NULL DEFAULT \'unknown\',
                    `path` VARCHAR(191) NULL,
                    `device_type` VARCHAR(16) NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_vitals_site` (`site_id`, `created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        return [
            'email_outbox' => 'CREATE TABLE IF NOT EXISTS email_outbox (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                to_email TEXT NOT NULL,
                subject TEXT NOT NULL,
                body TEXT NOT NULL,
                transport TEXT NOT NULL DEFAULT \'log\',
                status TEXT NOT NULL DEFAULT \'queued\',
                attempts INTEGER NOT NULL DEFAULT 0,
                last_error TEXT,
                sent_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'email_verifications' => 'CREATE TABLE IF NOT EXISTS email_verifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                expires_at TEXT NOT NULL,
                used_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'alert_rules' => 'CREATE TABLE IF NOT EXISTS alert_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                site_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                rule_type TEXT NOT NULL,
                threshold REAL NOT NULL DEFAULT 0,
                window_minutes INTEGER NOT NULL DEFAULT 60,
                channel TEXT NOT NULL DEFAULT \'email\',
                is_active INTEGER NOT NULL DEFAULT 1,
                last_triggered_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'annotations' => 'CREATE TABLE IF NOT EXISTS annotations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                site_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                label TEXT NOT NULL,
                category TEXT NOT NULL DEFAULT \'note\',
                happened_on TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'goals' => 'CREATE TABLE IF NOT EXISTS goals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                site_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                match_type TEXT NOT NULL DEFAULT \'path\',
                match_value TEXT NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'web_vitals' => 'CREATE TABLE IF NOT EXISTS web_vitals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                site_id INTEGER NOT NULL,
                metric TEXT NOT NULL,
                value REAL NOT NULL,
                rating TEXT NOT NULL DEFAULT \'unknown\',
                path TEXT,
                device_type TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        ];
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
