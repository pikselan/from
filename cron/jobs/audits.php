<?php
/** From cron job: SEO & Security audit terjadwal (Free manual 1x/hari). */
declare(strict_types=1);

use From\Database;
use From\Plans;
use From\Probes;
use From\Notifier;

$batch = max(1, min(10, (int) ($ctx['batch'] ?? 5)));
$sites = Database::all(
    'SELECT s.*, u.plan_code FROM sites s JOIN users u ON u.id = s.user_id
     WHERE s.is_active = 1 AND u.plan_code IN (\'starter\',\'premium\')
     ORDER BY s.id ASC LIMIT ?',
    [$batch * 3]
);
$done = 0;
foreach ($sites as $site) {
    if ($done >= $batch) break;
    $plan = Plans::get((string) $site['plan_code']);
    $seoEvery   = $plan['seo_audit'] === 'daily' ? 86400 : 604800;
    $secEvery   = $plan['security_audit'] === 'daily' ? 86400 : 604800;
    $lastSeo    = Database::scalar('SELECT MAX(checked_at) FROM seo_audits WHERE site_id = ?', [$site['id']]);
    $lastSec    = Database::scalar('SELECT MAX(checked_at) FROM security_audits WHERE site_id = ?', [$site['id']]);
    $needSeo    = !$lastSeo || (time() - strtotime((string) $lastSeo . ' UTC')) >= $seoEvery;
    $needSec    = !$lastSec || (time() - strtotime((string) $lastSec . ' UTC')) >= $secEvery;
    if (!$needSeo && !$needSec) continue;
    if ($needSeo) Probes::runSeo($site);
    if ($needSec) {
        $r = Probes::runSecurity($site);
        // SSL expiry alert untuk Premium (dedupe harian via Notifier)
        if (!empty($plan['ssl_alerts']) && !empty($r['ssl_expires_at'])) {
            $days = (int) ceil((strtotime($r['ssl_expires_at'] . ' 23:59:59 UTC') - time()) / 86400);
            if ($days <= 30) {
                Notifier::send((int) $site['user_id'], 'ssl_expiring',
                    'From Alert: SSL akan berakhir — ' . $site['domain'],
                    "Sertifikat TLS {$site['domain']} berakhir pada {$r['ssl_expires_at']} ({$days} hari lagi). Perbarui via AutoSSL cPanel.",
                    (int) $site['id'], ['domain' => $site['domain'], 'ssl_expires_at' => $r['ssl_expires_at']], 1440);
            }
        }
    }
    $done++;
}
return "audits: {$done} domain diaudit";
