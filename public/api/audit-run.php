<?php
/** From — POST /api/audit-run.php (audit manual dengan throttle paket) */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Database.php';
require_once dirname(__DIR__, 2) . '/src/Security.php';
require_once dirname(__DIR__, 2) . '/src/Session.php';
require_once dirname(__DIR__, 2) . '/src/Plans.php';
require_once dirname(__DIR__, 2) . '/src/AuditLog.php';
require_once dirname(__DIR__, 2) . '/src/Mailer.php';
require_once dirname(__DIR__, 2) . '/src/Auth.php';
require_once dirname(__DIR__, 2) . '/src/Sites.php';
require_once dirname(__DIR__, 2) . '/src/Analytics.php';
require_once dirname(__DIR__, 2) . '/src/Probes.php';
require_once dirname(__DIR__, 2) . '/src/Notifier.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST') api_error(405, 'Method tidak diizinkan.');
api_csrf_require();
$user = \From\Auth::current();
if (!$user) api_error(401, 'Autentikasi diperlukan.');
$in = api_input();
$siteId = (int) ($in['site_id'] ?? 0);
$type = (string) ($in['type'] ?? 'both');
if (!in_array($type, ['seo', 'security', 'both'], true)) api_error(400, 'Jenis audit tidak valid.');
$site = $siteId > 0 ? \From\Sites::find((int) $user['id'], $siteId) : null;
if (!$site || !(bool) $site['is_active']) api_error(404, 'Domain aktif tidak ditemukan.');
if (!\From\Security::rateLimit('manual_audit:' . $siteId, 6, 3600)) api_error(429, 'Terlalu banyak permintaan audit manual.');

$plan = (string) $user['plan_code'];
$minInterval = $plan === 'free' ? 86400 : ($plan === 'starter' ? 86400 : 3600); // Free: 1x/hari
$table = $type === 'seo' ? 'seo_audits' : ($type === 'security' ? 'security_audits' : null);
if ($table) {
    $last = \From\Database::scalar("SELECT MAX(checked_at) FROM {$table} WHERE site_id = ?", [$siteId]);
    if ($last && (time() - strtotime((string) $last . ' UTC')) < $minInterval) {
        api_error(429, 'Audit manual dibatasi 1x per 24 jam pada paket ini. Audit otomatis tetap berjalan lewat cron.');
    }
} else {
    $lastSeo = \From\Database::scalar('SELECT MAX(checked_at) FROM seo_audits WHERE site_id = ?', [$siteId]);
    $lastSec = \From\Database::scalar('SELECT MAX(checked_at) FROM security_audits WHERE site_id = ?', [$siteId]);
    if (($lastSeo && (time() - strtotime((string) $lastSeo . ' UTC')) < $minInterval)
        && ($lastSec && (time() - strtotime((string) $lastSec . ' UTC')) < $minInterval)) {
        api_error(429, 'Audit manual dibatasi 1x per 24 jam pada paket ini.');
    }
}
$out = [];
if ($type === 'seo' || $type === 'both') $out['seo'] = \From\Probes::runSeo($site);
if ($type === 'security' || $type === 'both') {
    $out['security'] = \From\Probes::runSecurity($site);
    if (!empty($out['security']['ssl_expires_at']) && \From\Plans::allows($plan, 'ssl_alerts')) {
        $days = (int) ceil((strtotime($out['security']['ssl_expires_at'] . ' 23:59:59 UTC') - time()) / 86400);
        if ($days <= 30) {
            \From\Notifier::send((int) $user['id'], 'ssl_expiring', 'From Alert: SSL akan berakhir — ' . $site['domain'],
                "Sertifikat TLS berakhir dalam {$days} hari.", $siteId, [], 1440);
        }
    }
}
\From\AuditLog::record('audit.manual_run', ['site_id' => $siteId, 'type' => $type], (int) $user['id']);
api_ok(['site_id' => $siteId, 'result' => $out]);
