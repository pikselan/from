<?php
/** From cron job: probe uptime terjadwal per paket (Free tidak otomatis). */
declare(strict_types=1);

use From\Database;
use From\Plans;
use From\Uptime;

$batch = max(1, min(30, (int) ($ctx['batch'] ?? 15)));
$state = Database::one('SELECT cursor_id FROM cron_state WHERE job_name = ?', ['uptime']);
$cursor = (int) ($state['cursor_id'] ?? 0);

$sites = Database::all(
    'SELECT s.*, u.plan_code FROM sites s JOIN users u ON u.id = s.user_id
     WHERE s.is_active = 1 AND s.id > ? AND u.plan_code IN (\'starter\',\'premium\')
     ORDER BY s.id ASC LIMIT ?',
    [$cursor, $batch * 2]
);
if (!$sites) {
    Database::q('INSERT INTO cron_state (job_name, cursor_id, last_run_at) VALUES (?, 0, ?)
                 ON DUPLICATE KEY UPDATE cursor_id = 0, last_run_at = VALUES(last_run_at)', ['uptime', Database::now()]);
    return 'uptime: wrap-around';
}
$done = 0;
$lastId = $cursor;
foreach ($sites as $site) {
    if ($done >= $batch) break;
    $lastId = (int) $site['id'];
    $interval = (int) Plans::get((string) $site['plan_code'])['uptime_interval'];
    if ($interval <= 0) continue;
    $last = Database::scalar('SELECT MAX(checked_at) FROM uptime_checks WHERE site_id = ?', [$site['id']]);
    if ($last && (time() - strtotime((string) $last . ' UTC')) < $interval * 60) continue;
    Uptime::probe($site);
    $done++;
}
Database::q('INSERT INTO cron_state (job_name, cursor_id, last_run_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE cursor_id = VALUES(cursor_id), last_run_at = VALUES(last_run_at)',
    ['uptime', $lastId, Database::now()]);
return "uptime: {$done} probe dari " . count($sites) . " kandidat";
