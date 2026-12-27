<?php

declare(strict_types=1);

/**
 * From — Schema Verifier
 *
 * Memeriksa berkas DDL (MySQL & SQLite) dan, bila database tujuan dapat dihubungi,
 * memastikan seluruh tabel/kolom benar-benar ada setelah import.
 *
 * Pemakaian:
 *   php scripts/check_schema.php              # lint DDL + verifikasi DB aktif (sesuai .env)
 *   php scripts/check_schema.php --ddl-only   # hanya lint berkas DDL (tanpa koneksi DB)
 *   node tools/php-wasm-runner.js cli scripts/check_schema.php
 *
 * Exit code: 0 = bersih, 1 = ada masalah.
 */

if (PHP_SAPI !== 'cli' && !defined('FROM_CLI_MODE')) {
    http_response_code(403);
    exit("CLI only.\n");
}

if (!defined('FROM_CLI_MODE')) {
    define('FROM_CLI_MODE', true);
}

putenv('FROM_CLI_MODE=1');
require_once dirname(__DIR__) . '/src/bootstrap.php';

use From\Core\Config;
use From\Core\Database;

$rootDir = dirname(__DIR__);
$ddlOnly = in_array('--ddl-only', $argv ?? [], true);

$problems = [];
$notes = [];

$fail = static function (string $message) use (&$problems): void {
    $problems[] = $message;
};
$ok = static function (string $message): void {
    echo "  [ok] {$message}\n";
};

/**
 * @return array<string, array{cols: list<string>, body: string}>
 */
$parseMysql = static function (string $sql): array {
    preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)? `(\w+)` \((.*?)\n\) ENGINE/s', $sql, $matches, PREG_SET_ORDER);
    $tables = [];
    foreach ($matches as $match) {
        preg_match_all('/^\s*`(\w+)`\s+[A-Z]/m', $match[2], $cols);
        $tables[$match[1]] = ['cols' => $cols[1], 'body' => $match[2]];
    }
    return $tables;
};

/**
 * @return array<string, list<string>>
 */
$parseSqlite = static function (string $sql): array {
    preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \((.*?)\n\);/s', $sql, $matches, PREG_SET_ORDER);
    $tables = [];
    foreach ($matches as $match) {
        preg_match_all('/^\s{4}(\w+)\s+/m', $match[2], $cols);
        $tables[$match[1]] = array_values(array_filter(
            $cols[1],
            static fn(string $c): bool => !in_array(strtoupper($c), ['PRIMARY', 'UNIQUE', 'FOREIGN', 'CHECK', 'CONSTRAINT', 'KEY', 'INDEX'], true)
        ));
    }
    return $tables;
};

echo "From — verifikasi skema database\n\n";
echo "DDL check\n";

$mysqlPath = $rootDir . '/database/database.sql';
$sqlitePath = $rootDir . '/database/schema_sqlite.sql';

foreach ([$mysqlPath => 'MySQL/MariaDB', $sqlitePath => 'SQLite'] as $path => $label) {
    if (!is_file($path)) {
        $fail("Berkas DDL {$label} tidak ditemukan: {$path}");
    }
}
if ($problems !== []) {
    echo implode("\n", array_map(static fn(string $p): string => "  [!!] {$p}", $problems)) . "\n";
    exit(1);
}

$mysqlSql = (string) file_get_contents($mysqlPath);
$sqliteSql = (string) file_get_contents($sqlitePath);

// 1. Backtick balance: menangkap identifier rusak seperti `dim_value(191)`
$lineNo = 0;
foreach (explode("\n", $mysqlSql) as $line) {
    $lineNo++;
    if (substr_count($line, '`') % 2 !== 0) {
        $fail("database.sql:{$lineNo} jumlah backtick ganjil (identifier rusak): " . trim($line));
    }
}
if ($problems === []) {
    $ok('setiap baris database.sql memiliki backtick berpasangan');
}

// 2. Panjang prefix indeks wajib di luar identifier: `kolom`(191), bukan `kolom(191)`
$prefixInside = preg_match_all('/`[a-z0-9_]+\(\s*\d+\s*\)`/i', $mysqlSql);
if ($prefixInside > 0) {
    $fail("database.sql: {$prefixInside} definisi indeks memakai prefix di dalam backtick (contoh salah: `dim_value(191)`, benar: `dim_value`(191))");
} else {
    $ok('tidak ada prefix panjang indeks yang tersembunyi di dalam backtick');
}

$mysqlTables = $parseMysql($mysqlSql);
$sqliteTables = $parseSqlite($sqliteSql);

if (count($mysqlTables) !== 22) {
    $fail('database.sql: jumlah tabel ' . count($mysqlTables) . ' (diharapkan 22)');
} else {
    $ok('database.sql mendefinisikan 22 tabel');
}
if (count($sqliteTables) !== 22) {
    $fail('schema_sqlite.sql: jumlah tabel ' . count($sqliteTables) . ' (diharapkan 22)');
} else {
    $ok('schema_sqlite.sql mendefinisikan 22 tabel');
}

// 3. Paritas tabel & kolom antar engine
$mysqlNames = array_keys($mysqlTables);
$sqliteNames = array_keys($sqliteTables);
if ($mysqlNames !== $sqliteNames) {
    $fail('urutan/nama tabel berbeda antar skema: hanya MySQL=' . implode(',', array_diff($mysqlNames, $sqliteNames))
        . ' hanya SQLite=' . implode(',', array_diff($sqliteNames, $mysqlNames)));
} else {
    $ok('nama tabel identik pada kedua skema');
}

$drift = [];
foreach ($mysqlTables as $table => $info) {
    if (($sqliteTables[$table] ?? []) !== $info['cols']) {
        $drift[] = $table;
    }
}
if ($drift !== []) {
    $fail('kolom tidak sinkron antara MySQL dan SQLite pada tabel: ' . implode(', ', $drift));
} else {
    $ok('seluruh daftar kolom identik pada kedua skema');
}

// 4. Tipe kolom foreign key harus sama persis dengan kolom tujuan (MySQL errno 3780)
$types = [];
foreach ($mysqlTables as $table => $info) {
    foreach ($info['cols'] as $col) {
        if (preg_match('/^\s*`' . preg_quote($col, '/') . '`\s+([A-Z]+(?: UNSIGNED)?)/m', $info['body'], $m)) {
            $types[$table][$col] = $m[1];
        }
    }
}
$fkProblems = [];
foreach ($mysqlTables as $table => $info) {
    preg_match_all('/CONSTRAINT `(\w+)` FOREIGN KEY \(`(\w+)`\) REFERENCES `(\w+)` \(`(\w+)`\)/', $info['body'], $fks, PREG_SET_ORDER);
    foreach ($fks as $fk) {
        $src = $types[$table][$fk[2]] ?? null;
        $dst = $types[$fk[3]][$fk[4]] ?? null;
        if ($src === null || $dst === null || $src !== $dst) {
            $fkProblems[] = "{$table}.{$fk[2]}({$src}) -> {$fk[3]}.{$fk[4]}({$dst})";
        }
    }
}
if ($fkProblems !== []) {
    $fail('tipe kolom foreign key tidak cocok: ' . implode('; ', $fkProblems));
} else {
    $ok('seluruh foreign key memakai tipe kolom yang sama dengan kolom tujuan');
}

$driver = strtolower((string) Config::get('db.driver', 'sqlite'));
$driverLabel = $driver === 'mysql' ? 'MySQL/MariaDB' : 'SQLite';
echo "\nDatabase check ({$driverLabel})\n";

if ($ddlOnly) {
    echo "  [--] dilewati karena --ddl-only\n";
} else {
    try {
        $tables = $driver === 'mysql'
            ? array_column(Database::fetchAll('SHOW TABLES'), array_key_first((array) Database::fetchOne('SHOW TABLES')) ?: 'Tables_in_db')
            : array_column(Database::fetchAll("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"), 'name');

        $missing = array_diff($mysqlNames, $tables);
        if ($missing !== []) {
            $fail('tabel belum ada di database: ' . implode(', ', $missing) . ' — import database/database.sql terlebih dahulu');
        } else {
            $ok('seluruh 22 tabel tersedia di database tujuan');
        }

        if ($missing === []) {
            $missingColumns = [];
            foreach ($mysqlTables as $table => $info) {
                $existing = $driver === 'mysql'
                    ? array_column(Database::fetchAll('SHOW COLUMNS FROM `' . $table . '`'), 'Field')
                    : array_column(Database::fetchAll('PRAGMA table_info(' . $table . ')'), 'name');
                foreach ($info['cols'] as $col) {
                    if (!in_array($col, $existing, true)) {
                        $missingColumns[] = "{$table}.{$col}";
                    }
                }
            }
            if ($missingColumns !== []) {
                $fail('kolom hilang: ' . implode(', ', array_slice($missingColumns, 0, 10)));
            } else {
                $ok('seluruh kolom pada 20 tabel tersedia');
            }

            // Indeks unik roll-up wajib ada supaya INSERT ... ON DUPLICATE KEY UPDATE idempoten.
            $hasDimUnique = $driver === 'mysql'
                ? (bool) Database::fetchOne("SHOW INDEX FROM `daily_dimension_stats` WHERE Key_name = 'uq_daily_dim'")
                : true;
            if ($hasDimUnique) {
                $ok('indeks unik uq_daily_dim tersedia (roll-up idempoten)');
            } else {
                $fail('indeks unik uq_daily_dim tidak ditemukan pada daily_dimension_stats');
            }
        }

        if ($driver === 'mysql') {
            $version = (string) Database::fetchValue('SELECT VERSION()');
            $notes[] = "server: {$version}";
            $charset = (string) Database::fetchValue(
                "SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()"
            );
            if (strtolower($charset) !== 'utf8mb4') {
                $fail("charset database '{$charset}' sebaiknya utf8mb4 agar emoji & karakter non-Latin aman");
            } else {
                $ok('charset database utf8mb4');
            }
        }
    } catch (\Throwable $e) {
        $fail('gagal memeriksa database: ' . $e->getMessage());
    }
}

echo "\n" . str_repeat('-', 62) . "\n";
foreach ($notes as $note) {
    echo "catatan: {$note}\n";
}
if ($problems === []) {
    echo "HASIL: BERSIH — skema & database siap dipakai.\n";
    exit(0);
}

echo "HASIL: DITEMUKAN " . count($problems) . " MASALAH\n";
foreach ($problems as $problem) {
    echo "  - {$problem}\n";
}
exit(1);
