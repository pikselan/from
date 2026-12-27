<?php

declare(strict_types=1);

/**
 * From — Single Stateless flock()-locked Cron Runner
 *
 * Recommended crontab entry (every 5 minutes):
 *   * * * * * /usr/bin/php /path/to/from/cron/run.php >> /dev/null 2>&1
 *
 * Optional per-module execution:
 *   php cron/run.php --module=rollup
 *   php cron/run.php --module=maintenance
 *   php cron/run.php --module=uptime
 *   php cron/run.php --module=audits
 *   php cron/run.php --module=digest
 *   php cron/run.php --module=mail
 *   php cron/run.php --module=alerts
 *   php cron/run.php --module=ops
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

use From\Core\Database;
use From\Core\Logger;

// Parse CLI flags (--module=..., --json, --force)
$moduleFilter = 'all';
$jsonOutput = false;
$forceRun = false;
$extraOptions = [];

$cliArgs = $GLOBALS['argv'] ?? ($argv ?? []);
foreach (array_slice($cliArgs, 1) as $arg) {
    if (str_starts_with($arg, '--module=')) {
        $moduleFilter = strtolower(trim(substr($arg, 9)));
    } elseif ($arg === '--json') {
        $jsonOutput = true;
    } elseif ($arg === '--force') {
        $forceRun = true;
    } elseif (str_starts_with($arg, '--lookback=')) {
        $extraOptions['lookback_days'] = (int) substr($arg, 11);
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "From cron runner\n\n";
        echo "Usage: php cron/run.php [--module=all|rollup|maintenance|uptime|audits|digest|mail|alerts|ops] [--json] [--force] [--lookback=DAYS]\n\n";
        echo "  --module=NAME   Run a single module (default: all)\n";
        echo "  --json          Emit machine-readable JSON summary\n";
        echo "  --force         Ignore an existing flock (use with care)\n";
        echo "  --lookback=DAYS Roll-up lookback window in days (0 = every recorded date)\n";
        exit(0);
    }
}

$validModules = ['all', 'rollup', 'maintenance', 'uptime', 'audits', 'digest', 'mail', 'alerts', 'ops'];
if (!in_array($moduleFilter, $validModules, true)) {
    fwrite(STDERR, "Invalid --module value: {$moduleFilter}. Allowed: " . implode(', ', $validModules) . "\n");
    exit(2);
}

Database::ensureInitialized();

// Acquire exclusive non-blocking flock() lock to prevent overlapping cron runs
$lockDir = (string) \From\Core\Config::get('app.storage_dir') . '/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0750, true);
}
$lockFile = $lockDir . '/cron_' . ($moduleFilter === 'all' ? 'master' : $moduleFilter) . '.lock';
$lockFp = @fopen($lockFile, 'c+');
if ($lockFp === false) {
    fwrite(STDERR, "Unable to open cron lock file: {$lockFile}\n");
    exit(1);
}

if (!$forceRun && !flock($lockFp, LOCK_EX | LOCK_NB)) {
    if ($jsonOutput) {
        echo json_encode(['ok' => true, 'skipped' => true, 'reason' => 'lock_held', 'module' => $moduleFilter]) . "\n";
    } else {
        echo "[cron] Another instance holds lock ({$lockFile}); skipping.\n";
    }
    fclose($lockFp);
    exit(0);
}

@ftruncate($lockFp, 0);
@fwrite($lockFp, (string) getmypid() . ' @ ' . gmdate('c') . "\n");
@fflush($lockFp);

$taskMap = [
    'rollup' => __DIR__ . '/tasks/rollup.php',
    'maintenance' => __DIR__ . '/tasks/maintenance.php',
    'uptime' => __DIR__ . '/tasks/uptime.php',
    'audits' => __DIR__ . '/tasks/audits.php',
    'digest' => __DIR__ . '/tasks/digest.php',
    'mail' => __DIR__ . '/tasks/mail.php',
    'alerts' => __DIR__ . '/tasks/alerts.php',
    'ops' => __DIR__ . '/tasks/ops.php',
];

$toRun = $moduleFilter === 'all' ? ['rollup', 'maintenance', 'uptime', 'audits', 'digest', 'mail', 'alerts', 'ops'] : [$moduleFilter];
$startedAt = microtime(true);
$results = [];
$errors = [];

foreach ($toRun as $mod) {
    $taskFile = $taskMap[$mod] ?? '';
    if ($taskFile === '' || !is_file($taskFile)) {
        $results[$mod] = ['status' => 'skipped_not_installed'];
        continue;
    }

    $t0 = microtime(true);
    try {
        $fn = require $taskFile;
        if (is_callable($fn)) {
            $out = $fn($extraOptions);
        } else {
            $out = ['status' => 'invalid_callable'];
        }
        $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
        $results[$mod] = array_merge(is_array($out) ? $out : [], [
            'status' => 'ok',
            'elapsed_ms' => $elapsedMs,
        ]);
        selfRecordCronState($mod, 'ok', $results[$mod]);
    } catch (\Throwable $e) {
        $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
        $errMsg = $e->getMessage();
        $errors[$mod] = $errMsg;
        $results[$mod] = [
            'status' => 'error',
            'error' => $errMsg,
            'elapsed_ms' => $elapsedMs,
        ];
        Logger::error('cron', "Cron module {$mod} failed", ['error' => $errMsg]);
        selfRecordCronState($mod, 'error', ['error' => $errMsg]);
    }
}

$totalMs = (int) round((microtime(true) - $startedAt) * 1000);
@unlink($lockFile);
flock($lockFp, LOCK_UN);
fclose($lockFp);

$summary = [
    'ok' => $errors === [],
    'module' => $moduleFilter,
    'ran_at_utc' => Database::nowUtc(),
    'total_elapsed_ms' => $totalMs,
    'results' => $results,
];

if ($jsonOutput) {
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    echo sprintf("[cron] module=%s status=%s elapsed=%dms\n", $moduleFilter, $errors === [] ? 'OK' : 'ERROR', $totalMs);
    foreach ($results as $k => $r) {
        echo sprintf("  - %-13s : %s %s\n", $k, (string) ($r['status'] ?? 'ok'), isset($r['elapsed_ms']) ? "({$r['elapsed_ms']}ms)" : '');
    }
}

exit($errors === [] ? 0 : 1);

function selfRecordCronState(string $module, string $status, array $meta): void
{
    try {
        $now = Database::nowUtc();
        $metaJson = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $existing = Database::fetchOne('SELECT task_name FROM cron_state WHERE task_name = ?', [$module]);
        if ($existing === null) {
            Database::execute(
                'INSERT INTO cron_state (task_name, last_run_at, last_status, last_meta_json) VALUES (?, ?, ?, ?)',
                [$module, $now, $status, $metaJson]
            );
        } else {
            Database::execute(
                'UPDATE cron_state SET last_run_at = ?, last_status = ?, last_meta_json = ? WHERE task_name = ?',
                [$now, $status, $metaJson, $module]
            );
        }
    } catch (\Throwable) {
        // Non-fatal state write
    }
}
