<?php
/**
 * From — Cron Runner Tunggal (cPanel)
 *
 * Satu entri cron cPanel menjalankan seluruh tugas secara stateless & bertahap
 * (contoh: setiap 5 menit):
 *   php /home/USER/from/cron/run.php
 *
 * Flock mencegah tumpang tindih; tiap job memakai batch kecil + cursor di
 * cron_state agar aman di bawah batas LVE shared hosting.
 * Dukungan pemanggilan modul terpisah:
 *   php cron/run.php --job=uptime
 *   php cron/run.php --job=rollup --batch=50
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once dirname(__DIR__) . '/src/Bootstrap.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Security.php';

use From\Database;

// Batas aman LVE
@ini_set('memory_limit', '128M');
@set_time_limit(300);

$args = [];
foreach (array_slice($argv, 1) as $a) {
    if (strpos($a, '--') === 0 && strpos($a, '=') !== false) {
        list($k, $v) = explode('=', substr($a, 2), 2);
        $args[$k] = $v;
    } else {
        $args[trim($a, '-')] = true;
    }
}

$lockPath = from_config()['base_path'] . '/storage/cron.lock';
$lockDir = dirname($lockPath);
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0750, true);
}
$lock = @fopen($lockPath, 'c');
if ($lock === false) {
    fwrite(STDERR, "Tidak dapat membuka file lock cron.\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    from_log('Cron dilewati: runner lain masih berjalan (flock).', 'info');
    exit(0);
}

$start = microtime(true);
$budget = (int) ($args['budget'] ?? 240); // detik
$maxJobs = (int) ($args['max-jobs'] ?? 6);
$batch = max(1, min(200, (int) ($args['batch'] ?? 25)));
$force = isset($args['force']);

/** @var array<string,int> interval minimum antar run per job (detik) */
$schedule = [
    'rollup'    => 300,   // 5 menit
    'uptime'    => 300,   // 5 menit (job内部 mengecek interval per paket)
    'audits'    => 900,   // 15 menit
    'billing'   => 3600,  // 1 jam
    'digest'    => 43200, // 12 jam (job mengecek harian/mingguan)
    'retention' => 43200, // 12 jam
];

$onlyJob = isset($args['job']) && is_string($args['job']) ? preg_replace('/[^a-z]/', '', strtolower($args['job'])) : null;
if ($onlyJob !== null && !isset($schedule[$onlyJob])) {
    fwrite(STDERR, "Job tidak dikenal: {$onlyJob}\n");
    flock($lock, LOCK_UN);
    fclose($lock);
    exit(1);
}

$jobsToRun = $onlyJob !== null ? [$onlyJob] : array_keys($schedule);
$due = [];
foreach ($jobsToRun as $job) {
    $state = Database::one('SELECT last_run_at FROM cron_state WHERE job_name = ?', [$job]);
    $last = $state && $state['last_run_at'] ? strtotime($state['last_run_at'] . ' UTC') : 0;
    $overdue = time() - $last;
    if ($force || $onlyJob !== null || !$last || $overdue >= $schedule[$job]) {
        $due[] = ['job' => $job, 'overdue' => $overdue];
    }
}
// Prioritaskan job paling lama tertunda agar digest/billing/retention tidak kelaparan
usort($due, function ($a, $b) { return $b['overdue'] <=> $a['overdue']; });
if (!$force && $onlyJob === null) {
    $due = array_slice($due, 0, $maxJobs);
}
$ran = 0;

foreach ($due as $entry) {
    $job = $entry['job'];
    if ((microtime(true) - $start) > $budget) {
        break;
    }
    $file = __DIR__ . '/jobs/' . $job . '.php';
    if (!is_file($file)) {
        from_log("Cron job belum tersedia: {$job}", 'warning');
        continue;
    }
    try {
        $ctx = ['started_at' => microtime(true), 'batch' => $batch, 'force' => $force, 'job' => $job];
        $message = (string) require $file;
        Database::q(
            'INSERT INTO cron_state (job_name, last_run_at, last_status) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE last_run_at = VALUES(last_run_at), last_status = VALUES(last_status)',
            [$job, Database::now(), substr($message, 0, 200)]
        );
        from_log('Cron ' . $job . ': ' . $message, 'info');
        $ran++;
    } catch (\Throwable $e) {
        Database::q(
            'INSERT INTO cron_state (job_name, last_run_at, last_status) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE last_run_at = VALUES(last_run_at), last_status = VALUES(last_status)',
            [$job, Database::now(), 'ERROR: ' . substr($e->getMessage(), 0, 180)]
        );
        from_log('Cron ' . $job . ' GAGAL: ' . $e->getMessage(), 'error');
        $ran++;
    }
}

flock($lock, LOCK_UN);
fclose($lock);
if (isset($args['verbose'])) {
    echo 'From cron selesai: ' . $ran . ' job, ' . round(microtime(true) - $start, 2) . "s\n";
}
exit(0);
