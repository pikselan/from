<?php
/** From cron job: digest email mingguan (Starter) & harian/mingguan (Premium). */
declare(strict_types=1);

use From\Database;
use From\Analytics;
use From\Mailer;
use From\Plans;

$users = Database::all(
    "SELECT u.*, s.digest_frequency FROM users u JOIN subscriptions s ON s.user_id = u.id
     WHERE u.status = 'active' AND u.plan_code IN ('starter','premium')
       AND (s.status = 'active' OR s.status = 'trial') LIMIT 50"
);
$sent = 0;
$dow = (int) gmdate('N'); // 1=Senin..7=Minggu
foreach ($users as $u) {
    $freq = (string) ($u['digest_frequency'] ?: Plans::get((string) $u['plan_code'])['digest']);
    $wantDaily = $freq === 'daily' && $u['plan_code'] === 'premium';
    $wantWeekly = $freq === 'weekly' && $dow === 1;
    if (!$wantDaily && !$wantWeekly) continue;
    $ids = Analytics::siteIdsForUser((int) $u['id']);
    if (!$ids) continue;
    $days = $wantDaily ? 1 : 7;
    $from = gmdate('Y-m-d', time() - ($days - 1) * 86400);
    $to = gmdate('Y-m-d');
    $sum = Analytics::summary($ids, $from, $to);
    $kind = $wantDaily ? 'digest_daily' : 'digest_weekly';
    $dedupe = $wantDaily ? gmdate('Y-m-d') : gmdate('o-W');
    $already = Database::scalar('SELECT 1 FROM alert_deliveries WHERE channel = ? AND kind = ? AND dedupe_key = ?',
        ['email', $kind, $dedupe]);
    if ($already) continue;
    $html = Mailer::layout('Ringkasan From (' . ($wantDaily ? 'Harian' : 'Mingguan') . ')',
        '<p>Halo ' . e($u['name']) . ',</p>'
        . '<p>Ringkasan analitik ' . e($from) . ' – ' . e($to) . ':</p>'
        . '<ul><li><strong>Pageviews:</strong> ' . number_format((int) $sum['pageviews']) . '</li>'
        . '<li><strong>Unique Visitors:</strong> ' . number_format((int) $sum['unique_visitors']) . '</li>'
        . '<li><strong>Sessions:</strong> ' . number_format((int) $sum['sessions']) . '</li>'
        . '<li><strong>Bounce Rate:</strong> ' . e(number_format((float) $sum['bounce_rate'], 1)) . '%</li></ul>'
        . '<p><a href="' . e(from_url('dashboard')) . '">Buka dashboard From →</a></p>');
    if (Mailer::send((string) $u['email'], 'Ringkasan From ' . ($wantDaily ? 'harian' : 'mingguan'), $html)) {
        Database::q('INSERT IGNORE INTO alert_deliveries (user_id, channel, kind, dedupe_key) VALUES (?, ?, ?, ?)',
            [(int) $u['id'], 'email', $kind, $dedupe]);
        $sent++;
    }
}
return "digest: {$sent} email terkirim";
