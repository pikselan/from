<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\Database;
use From\Core\Logger;
use From\Core\Migrations;

/**
 * OpsService — kesehatan instalasi, status backup, cron, dan pembersihan data
 * sesuai kebijakan retensi. Dipakai /healthz dan /admin/ops.
 */
final class OpsService
{
    /**
     * @return array{ok: bool, checks: list<array{name: string, ok: bool, detail: string}>, generated_at: string}
     */
    public static function health(): array
    {
        $checks = [];

        $dbOk = false;
        $dbDetail = '';
        try {
            $dbOk = (int) Database::fetchValue('SELECT 1') === 1;
            $dbDetail = strtolower((string) Config::get('db.driver', 'sqlite'));
        } catch (\Throwable $e) {
            $dbDetail = $e->getMessage();
        }
        $checks[] = ['name' => 'database', 'ok' => $dbOk, 'detail' => $dbDetail];

        $storage = (string) Config::get('app.storage_dir');
        $writable = is_dir($storage) && is_writable($storage);
        $checks[] = ['name' => 'storage', 'ok' => $writable, 'detail' => $writable ? $storage : 'tidak dapat ditulis: ' . $storage];

        $marker = $storage . '/cache/schema-version.txt';
        $version = is_file($marker) ? trim((string) @file_get_contents($marker)) : '';
        $checks[] = ['name' => 'schema', 'ok' => $version !== '' && str_starts_with($version, (string) Migrations::VERSION . ':'), 'detail' => $version !== '' ? $version : 'belum ada penanda'];

        $lastCron = (string) (Database::fetchValue('SELECT MAX(last_run_at) FROM cron_state') ?? '');
        $cronOk = $lastCron !== '';
        $checks[] = ['name' => 'cron', 'ok' => $cronOk, 'detail' => $lastCron !== '' ? $lastCron . ' UTC' : 'belum pernah berjalan'];

        $mail = MailService::stats();
        $checks[] = ['name' => 'mail', 'ok' => $mail['failed'] < 20, 'detail' => 'antrean ' . $mail['queued'] . ' · gagal ' . $mail['failed'] . ' · terkirim 24 jam ' . $mail['sent_24h'] . ' (transport: ' . MailService::transport() . ')'];

        $backup = self::latestBackup();
        $checks[] = ['name' => 'backup', 'ok' => $backup !== null, 'detail' => $backup === null ? 'belum ada berkas backup' : $backup['name'] . ' · ' . $backup['size_human'] . ' · ' . $backup['modified_at']];

        $diskFree = @disk_free_space($storage);
        $checks[] = ['name' => 'disk', 'ok' => $diskFree === false || $diskFree > 200 * 1024 * 1024, 'detail' => $diskFree === false ? 'tidak diketahui' : round($diskFree / 1048576) . ' MB bebas'];

        $ok = true;
        foreach ($checks as $check) {
            $ok = $ok && $check['ok'];
        }
        return ['ok' => $ok, 'checks' => $checks, 'generated_at' => Database::nowUtc()];
    }

    /** @return array{name: string, size_human: string, modified_at: string, path: string}|null */
    public static function latestBackup(): ?array
    {
        $dir = (string) Config::get('backup.dir', Config::get('app.storage_dir') . '/backups');
        if (!is_dir($dir)) {
            return null;
        }
        $files = glob($dir . '/*') ?: [];
        if ($files === []) {
            return null;
        }
        usort($files, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
        $newest = $files[0];
        return [
            'name' => basename($newest),
            'size_human' => self::humanSize((int) @filesize($newest)),
            'modified_at' => gmdate('Y-m-d H:i', (int) @filemtime($newest)) . ' UTC',
            'path' => $newest,
        ];
    }

    /**
     * @return list<array{name: string, size_human: string, modified_at: string}>
     */
    public static function backups(int $limit = 10): array
    {
        $dir = (string) Config::get('backup.dir', Config::get('app.storage_dir') . '/backups');
        $files = is_dir($dir) ? (glob($dir . '/*') ?: []) : [];
        usort($files, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
        $out = [];
        foreach (array_slice($files, 0, $limit) as $file) {
            $out[] = [
                'name' => basename($file),
                'size_human' => self::humanSize((int) @filesize($file)),
                'modified_at' => gmdate('Y-m-d H:i', (int) @filemtime($file)) . ' UTC',
            ];
        }
        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function cronState(): array
    {
        return Database::fetchAll('SELECT task_name, last_run_at, last_status, last_meta_json FROM cron_state ORDER BY task_name ASC');
    }

    /**
     * Hapus raw_events & web_vitals yang melewati masa retensi paket.
     * @return array{raw_events: int, web_vitals: int, cutoff: string}
     */
    public static function purgeOldData(?int $days = null): array
    {
        $days = $days ?? (int) (SettingsService::get('ops.raw_events_retention_days') ?? 90);
        $days = max(1, min(730, $days));
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        $events = Database::execute('DELETE FROM raw_events WHERE created_at < ?', [$cutoff]);
        $vitals = 0;
        try {
            $vitals = Database::execute('DELETE FROM web_vitals WHERE created_at < ?', [$cutoff]);
        } catch (\Throwable $e) {
            $vitals = 0;
        }
        Logger::info('ops', 'Purged raw data older than retention window', ['cutoff' => $cutoff, 'events' => $events, 'vitals' => $vitals]);
        return ['raw_events' => $events, 'web_vitals' => $vitals, 'cutoff' => $cutoff];
    }

    public static function humanSize(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 1) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
}
