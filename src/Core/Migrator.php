<?php

declare(strict_types=1);

namespace From\Core;

use PDO;

final class Migrator
{
    public static function migrateSqlite(PDO $pdo): void
    {
        $schemaPath = (string) Config::get('app.root_dir') . '/database/schema_sqlite.sql';
        if (!is_file($schemaPath)) {
            throw new \RuntimeException('SQLite schema file missing: ' . $schemaPath);
        }
        $sql = (string) file_get_contents($schemaPath);
        $statements = array_filter(array_map('trim', explode(';', $sql)));
        foreach ($statements as $stmt) {
            if ($stmt !== '' && !str_starts_with($stmt, '--')) {
                $pdo->exec($stmt);
            }
        }
        Logger::info('db', 'Initialized SQLite schema cleanly', ['path' => $schemaPath]);
    }

    public static function migrateMysql(PDO $pdo): void
    {
        $schemaPath = (string) Config::get('app.root_dir') . '/database/database.sql';
        if (!is_file($schemaPath)) {
            throw new \RuntimeException('MySQL schema file missing: ' . $schemaPath);
        }
        $sql = (string) file_get_contents($schemaPath);
        $lines = explode("\n", $sql);
        $filtered = [];
        foreach ($lines as $line) {
            if (str_starts_with(trim($line), '--')) {
                continue;
            }
            $filtered[] = $line;
        }
        $cleanSql = implode("\n", $filtered);
        $statements = array_filter(array_map('trim', explode(';', $cleanSql)));
        foreach ($statements as $stmt) {
            if ($stmt !== '') {
                $pdo->exec($stmt);
            }
        }
        Logger::info('db', 'Applied MariaDB/MySQL schema cleanly', ['path' => $schemaPath]);
    }
}
