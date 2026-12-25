<?php

declare(strict_types=1);

/**
 * Cron Task: Scheduled SEO Diagnostic Lite & Security Header/TLS Audits (Starter & Premium).
 */

use From\Core\Database;
use From\Services\SecurityAuditService;
use From\Services\SeoAuditService;

return static function (array $options = []): array {
    $sites = Database::fetchAll(
        'SELECT s.*, u.plan_code, u.status AS user_status
         FROM sites s
         INNER JOIN users u ON u.id = s.user_id
         WHERE s.is_active = 1 AND s.is_locked = 0 AND u.status = \'active\'
         ORDER BY s.id ASC LIMIT 50'
    );

    $seoRan = 0;
    $secRan = 0;

    foreach ($sites as $site) {
        $plan = \From\Core\Config::plan((string) ($site['plan_code'] ?? 'free'));
        if (empty($plan['seo_auto_schedule'])) {
            continue;
        }
        $intervalHours = max(24, (int) ($plan['audit_interval_hours'] ?? 168));
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($intervalHours * 3600));
        $sid = (int) $site['id'];

        $lastSeo = Database::fetchValue('SELECT MAX(checked_at) FROM seo_audits WHERE site_id = ?', [$sid]);
        if ($lastSeo === null || (string) $lastSeo < $cutoff) {
            try {
                SeoAuditService::auditSite($site, false);
                $seoRan++;
            } catch (\Throwable $e) {
                \From\Core\Logger::warning('cron.audits', 'SEO audit skipped for site', [
                    'site_id' => $sid,
                    'domain' => (string) $site['domain'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $lastSec = Database::fetchValue('SELECT MAX(checked_at) FROM security_audits WHERE site_id = ?', [$sid]);
        if ($lastSec === null || (string) $lastSec < $cutoff) {
            try {
                SecurityAuditService::auditSite($site, false);
                $secRan++;
            } catch (\Throwable $e) {
                \From\Core\Logger::warning('cron.audits', 'Security audit skipped for site', [
                    'site_id' => $sid,
                    'domain' => (string) $site['domain'],
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    return [
        'module' => 'audits',
        'seo_audits_run' => $seoRan,
        'security_audits_run' => $secRan,
    ];
};
