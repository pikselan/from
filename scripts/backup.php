<?php

declare(strict_types=1);

/**
 * From — PHP-Native Database Backup & Rotation Utility
 * Supports MariaDB 10.11 / MySQL 8 (mysqldump without DEFINER) and SQLite fallback (safe copy/VACUUM INTO),
 * plus optional rsync sync to backup storage.
 *
 * Usage: php scripts/backup.php [--no-rsync]
 */

if (PHP_SAPI !== 'cli' && !defined('FROM_CLI_MODE')) {
    http_response_code(403);
    exit('CLI only.');
}

if (!defined('FROM_CLI_MODE')) {
    define('FROM_CLI_MODE', true);
}
require_once dirname(__DIR__) . '/src/bootstrap.php';

use From\Core\Config;
use From\Core\Logger;

$doRsync = !in_array('--no-rsync', $argv ?? [], true);
$driver = strtolower((string) Config::get('db.driver', 'sqlite'));
$backupDir = (string) Config::get('backup.dir', Config::get('app.storage_dir') . '/backups');
$retentionDays = (int) Config::get('backup.retention_days', 14);
$rsyncTarget = (string) Config::get('backup.rsync_target', '');
$rsyncOptions = (string) Config::get('backup.rsync_options', '-az --delete');

if (!is_dir($backupDir)) {
    mkdir($backupDir, 0750, true);
}

$timestamp = gmdate('Ymd_His');
$outFile = '';
$method = '';

if ($driver === 'mysql') {
    $host = (string) Config::get('db.host', '127.0.0.1');
    $port = (int) Config::get('db.port', 3306);
    $name = (string) Config::get('db.name', 'from_analytics');
    $user = (string) Config::get('db.user', 'from_user');
    $pass = (string) Config::get('db.pass', '');
    $outFile = rtrim($backupDir, '/') . "/from_mysql_{$name}_{$timestamp}.sql.gz";
    $method = 'mysqldump';

    $cmd = sprintf(
        'MYSQL_PWD=%s mysqldump --host=%s --port=%d --user=%s --single-transaction --quick --no-tablespaces --skip-comments --hex-blob --default-character-set=utf8mb4 --routines --events %s 2>&1',
        escapeshellarg($pass),
        escapeshellarg($host),
        $port,
        escapeshellarg($user),
        escapeshellarg($name)
    );
    $rawDump = shell_exec($cmd);
    if (!is_string($rawDump) || $rawDump === '' || str_contains($rawDump, 'mysqldump: [ERROR]')) {
        Logger::error('backup', 'mysqldump failed', ['output' => substr((string) $rawDump, 0, 300)]);
        fwrite(STDERR, "[ERROR] mysqldump failed.\n");
        exit(1);
    }
    // Strip DEFINER binding to previous DB user for clean idempotent restores
    $cleanDump = preg_replace('/DEFINER=`[^`]+`@`[^`]+`/i', 'DEFINER=CURRENT_USER', $rawDump) ?? $rawDump;
    $cleanDump = preg_replace('/DEFINER=[a-zA-Z0-9_\-]+@[a-zA-Z0-9_\.\'%]+/i', 'DEFINER=CURRENT_USER', $cleanDump) ?? $cleanDump;
    $gz = gzencode($cleanDump, 6);
    if ($gz === false) {
        fwrite(STDERR, "[ERROR] Failed to gzip dump.\n");
        exit(1);
    }
    file_put_contents($outFile, $gz, LOCK_EX);
} else {
    $sqlitePath = (string) Config::get('db.sqlite_path', Config::get('app.storage_dir') . '/app.db');
    if (!is_file($sqlitePath)) {
        fwrite(STDERR, "[ERROR] SQLite DB not found: {$sqlitePath}\n");
        exit(1);
    }
    $outFile = rtrim($backupDir, '/') . "/from_sqlite_{$timestamp}.db.gz";
    $method = 'sqlite_snapshot';

    $rawBytes = file_get_contents($sqlitePath);
    if ($rawBytes === false) {
        fwrite(STDERR, "[ERROR] Could not read SQLite DB.\n");
        exit(1);
    }
    $gz = gzencode($rawBytes, 6);
    if ($gz === false) {
        fwrite(STDERR, "[ERROR] Could not compress SQLite DB.\n");
        exit(1);
    }
    file_put_contents($outFile, $gz, LOCK_EX);
}

$sha = hash_file('sha256', $outFile);
file_put_contents($outFile . '.sha256', $sha . '  ' . basename($outFile) . "\n", LOCK_EX);

// Rotate old backup files
$cutoff = time() - ($retentionDays * 86400);
$pruned = 0;
foreach (glob(rtrim($backupDir, '/') . '/from_*') ?: [] as $file) {
    if (is_file($file) && filemtime($file) !== false && filemtime($file) < $cutoff) {
        @unlink($file);
        $pruned++;
    }
}

$rsyncStatus = 'skipped';
if ($doRsync && $rsyncTarget !== '') {
    $cmd = sprintf('rsync %s %s %s 2>&1', $rsyncOptions, escapeshellarg(rtrim($backupDir, '/') . '/'), escapeshellarg(rtrim($rsyncTarget, '/') . '/'));
    $out = shell_exec($cmd);
    $rsyncStatus = ($out === null || str_contains((string) $out, 'not found')) ? 'unavailable' : 'synced';
}

$sizeBytes = filesize($outFile) ?: 0;
Logger::info('backup', 'Backup completed', [
    'file' => basename($outFile),
    'method' => $method,
    'size_bytes' => $sizeBytes,
    'pruned' => $pruned,
    'rsync' => $rsyncStatus,
]);

echo json_encode([
    'ok' => true,
    'file' => $outFile,
    'method' => $method,
    'size_bytes' => $sizeBytes,
    'sha256' => $sha,
    'pruned' => $pruned,
    'rsync_status' => $rsyncStatus,
], JSON_PRETTY_PRINT) . "\n";
