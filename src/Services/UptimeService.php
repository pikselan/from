<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\I18n;
use From\Core\Database;
use From\Core\SsrfGuard;

/**
 * Uptime & Latency Monitor Service (Section 2C).
 * Enforces Hard Invariant #3 (SsrfGuard <=10s timeout, <=1MB cap, validated redirects),
 * consecutive failure threshold before marking DOWN, incident lifecycle, and cooldown alerts.
 */
final class UptimeService
{
    /**
     * Probe a single site's configured uptime endpoint (or https://{domain}/).
     * Records check into uptime_checks and manages uptime_incidents + alerts.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $ownerPlan
     * @return array<string, mixed>
     */
    public static function probeSite(array $site, array $ownerPlan, bool $allowPrivateForTests = false): array
    {
        $siteId = (int) $site['id'];
        $ownerId = (int) $site['user_id'];
        $domain = (string) $site['domain'];
        $targetUrl = trim((string) ($site['uptime_url'] ?? ''));
        if ($targetUrl === '') {
            $targetUrl = 'https://' . $domain . '/';
        }

        $failThreshold = max(1, min(5, (int) ($site['uptime_fail_threshold'] ?? 3)));
        $degradedMs = (int) Config::get('monitoring.uptime_degraded_ms', 2000);

        $probe = SsrfGuard::safeHttpFetch($targetUrl, [
            'method' => 'GET',
            'timeout' => 8,
            'max_bytes' => 262144, // 256 KB is plenty for uptime check (< 1 MB cap)
            'retries' => 1,       // Lightweight single retry on transient network error
            'allow_private' => $allowPrivateForTests,
            'user_agent' => 'FromUptimeMonitor/1.0 (+https://from.app)',
        ]);

        $httpCode = (int) $probe['status_code'];
        $latencyMs = (int) $probe['latency_ms'];
        $errMsg = $probe['error'];

        $status = self::classifyProbeResult($httpCode, $latencyMs, $degradedMs);
        if ($status === 'down') {
            if ($errMsg === null || $errMsg === '') {
                $errMsg = $httpCode > 0 ? "HTTP {$httpCode}" : I18n::t('Connection failed or timed out');
            }
        } else {
            $errMsg = null;
        }

        $now = Database::nowUtc();

        Database::execute(
            'INSERT INTO uptime_checks (site_id, status, http_code, latency_ms, error_message, checked_at)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$siteId, $status, $httpCode, $latencyMs, $errMsg !== null ? mb_substr($errMsg, 0, 250) : null, $now]
        );

        // Manage consecutive failures & incident lifecycle
        $openIncident = Database::fetchOne(
            'SELECT * FROM uptime_incidents WHERE site_id = ? AND is_open = 1 ORDER BY id DESC LIMIT 1',
            [$siteId]
        );

        $alertTriggered = false;
        $incidentState = 'healthy';

        if ($status === 'down') {
            if ($openIncident !== null) {
                $newFails = (int) $openIncident['consecutive_failures'] + 1;
                Database::execute(
                    'UPDATE uptime_incidents SET consecutive_failures = ?, reason = ? WHERE id = ?',
                    [$newFails, mb_substr((string) $errMsg, 0, 250), (int) $openIncident['id']]
                );
                $incidentState = 'down_open';

                // Re-notify if cooldown elapsed & plan allows uptime_alerts
                if (!empty($ownerPlan['uptime_alerts']) && AlertService::acquireCooldownSlot($ownerId, $siteId, 'uptime_down')) {
                    self::dispatchDownAlerts($ownerId, $site, $ownerPlan, (string) $errMsg, $newFails);
                    Database::execute('UPDATE uptime_incidents SET last_notified_at = ? WHERE id = ?', [$now, (int) $openIncident['id']]);
                    $alertTriggered = true;
                }
            } else {
                // Count consecutive recent 'down' checks since last 'up'/'degraded' check
                $recent = Database::fetchAll(
                    'SELECT status FROM uptime_checks WHERE site_id = ? ORDER BY id DESC LIMIT ?',
                    [$siteId, $failThreshold]
                );
                $consecutiveDown = 0;
                foreach ($recent as $r) {
                    if ($r['status'] === 'down') {
                        $consecutiveDown++;
                    } else {
                        break;
                    }
                }

                if ($consecutiveDown >= $failThreshold) {
                    Database::execute(
                        'INSERT INTO uptime_incidents (site_id, started_at, resolved_at, last_notified_at, reason, consecutive_failures, is_open)
                         VALUES (?, ?, NULL, NULL, ?, ?, 1)',
                        [$siteId, $now, mb_substr((string) $errMsg, 0, 250), $consecutiveDown]
                    );
                    $incidentState = 'down_opened';
                    if (!empty($ownerPlan['uptime_alerts']) && AlertService::acquireCooldownSlot($ownerId, $siteId, 'uptime_down')) {
                        self::dispatchDownAlerts($ownerId, $site, $ownerPlan, (string) $errMsg, $consecutiveDown);
                        Database::execute(
                            'UPDATE uptime_incidents SET last_notified_at = ? WHERE site_id = ? AND is_open = 1',
                            [$now, $siteId]
                        );
                        $alertTriggered = true;
                    }
                } else {
                    $incidentState = 'pending_threshold';
                }
            }
        } else {
            // Site is up or degraded -> resolve any open incident
            if ($openIncident !== null) {
                Database::execute(
                    'UPDATE uptime_incidents SET resolved_at = ?, is_open = 0 WHERE id = ?',
                    [$now, (int) $openIncident['id']]
                );
                $incidentState = 'recovered';
                if (!empty($ownerPlan['uptime_alerts'])) {
                    self::dispatchRecoveryAlerts($ownerId, $site, $ownerPlan, $httpCode, $latencyMs);
                    $alertTriggered = true;
                }
            }
        }

        return [
            'site_id' => $siteId,
            'target_url' => $targetUrl,
            'status' => $status,
            'http_code' => $httpCode,
            'latency_ms' => $latencyMs,
            'error' => $errMsg,
            'incident_state' => $incidentState,
            'alert_triggered' => $alertTriggered,
            'fail_threshold' => $failThreshold,
            'checked_at' => $now,
        ];
    }

    /**
     * Classify a probe result into up / degraded / down.
     * 2xx–3xx responses are healthy; latency above the degraded threshold downgrades to "degraded".
     * Anything else (4xx/5xx/timeout/DNS/SSRF rejection) counts as a failure.
     */
    public static function classifyProbeResult(int $httpCode, int $latencyMs, ?int $degradedMs = null): string
    {
        if ($httpCode < 200 || $httpCode >= 400) {
            return 'down';
        }
        $threshold = $degradedMs ?? (int) Config::get('monitoring.uptime_degraded_ms', 2000);
        return $latencyMs >= $threshold ? 'degraded' : 'up';
    }

    /**
     * Get uptime summary, latency metrics, recent checks, and incidents for a site.
     * @return array<string, mixed>
     */
    public static function getSiteUptimeSummary(int $siteId, int $days = 30): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(1, $days) * 86400));
        $agg = Database::fetchOne(
            "SELECT
                COUNT(*) AS total_checks,
                SUM(CASE WHEN status IN ('up', 'degraded') THEN 1 ELSE 0 END) AS up_checks,
                SUM(CASE WHEN status = 'down' THEN 1 ELSE 0 END) AS down_checks,
                COALESCE(ROUND(AVG(CASE WHEN latency_ms > 0 THEN latency_ms END)), 0) AS avg_latency_ms,
                COALESCE(MAX(latency_ms), 0) AS max_latency_ms
             FROM uptime_checks
             WHERE site_id = ? AND checked_at >= ?",
            [$siteId, $cutoff]
        );

        $total = (int) ($agg['total_checks'] ?? 0);
        $up = (int) ($agg['up_checks'] ?? 0);
        $uptimePct = $total > 0 ? round(($up / $total) * 100, 2) : 100.0;

        $checks = Database::fetchAll(
            'SELECT id, status, http_code, latency_ms, error_message, checked_at
             FROM uptime_checks WHERE site_id = ? ORDER BY checked_at DESC, id DESC LIMIT 40',
            [$siteId]
        );
        $checksAsc = array_reverse($checks);

        $incidents = Database::fetchAll(
            'SELECT id, started_at, resolved_at, last_notified_at, reason, consecutive_failures, is_open
             FROM uptime_incidents WHERE site_id = ? ORDER BY started_at DESC, id DESC LIMIT 20',
            [$siteId]
        );

        $latest = $checks[0] ?? null;
        $openIncident = null;
        foreach ($incidents as $inc) {
            if ((int) $inc['is_open'] === 1) {
                $openIncident = $inc;
                break;
            }
        }

        return [
            'uptime_pct' => $uptimePct,
            'total_checks' => $total,
            'up_checks' => $up,
            'down_checks' => (int) ($agg['down_checks'] ?? 0),
            'avg_latency_ms' => (int) ($agg['avg_latency_ms'] ?? 0),
            'max_latency_ms' => (int) ($agg['max_latency_ms'] ?? 0),
            'current_status' => $openIncident !== null ? 'down' : (string) ($latest['status'] ?? 'unknown'),
            'latest_check' => $latest,
            'checks' => $checksAsc,
            'incidents' => $incidents,
            'open_incident' => $openIncident,
        ];
    }

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $plan
     */
    private static function dispatchDownAlerts(int $ownerId, array $site, array $plan, string $reason, int $consecutiveFails): void
    {
        $user = Database::fetchOne('SELECT id, name, email FROM users WHERE id = ?', [$ownerId]);
        if ($user === null) {
            return;
        }
        $siteId = (int) $site['id'];
        $domain = (string) $site['domain'];
        $title = "[DOWN] {$domain} Tidak Dapat Diakses ({$consecutiveFails}x berturut-turut)";
        $msg = "Monitor Uptime mendeteksi {$domain} DOWN ({$reason}) setelah {$consecutiveFails} kegagalan berturut-turut.";

        NotificationService::push($ownerId, $siteId, 'uptime_down', 'critical', $title, $msg);
        AlertService::sendEmail((string) $user['email'], $title, "Halo {$user['name']},\n\n{$msg}\n\nSalam,\nFrom Analytics");
        if (!empty($plan['webhook_alerts'])) {
            AlertService::sendWebhook($ownerId, 'uptime.down', [
                'site_id' => $siteId,
                'domain' => $domain,
                'reason' => $reason,
                'consecutive_failures' => $consecutiveFails,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $plan
     */
    private static function dispatchRecoveryAlerts(int $ownerId, array $site, array $plan, int $httpCode, int $latencyMs): void
    {
        $user = Database::fetchOne('SELECT id, name, email FROM users WHERE id = ?', [$ownerId]);
        if ($user === null) {
            return;
        }
        $siteId = (int) $site['id'];
        $domain = (string) $site['domain'];
        $title = "[RECOVERED] {$domain} Kembali Online";
        $msg = "Monitor Uptime mengonfirmasi {$domain} kembali normal (HTTP {$httpCode}, latensi {$latencyMs} ms).";

        NotificationService::push($ownerId, $siteId, 'uptime_recovered', 'info', $title, $msg);
        AlertService::sendEmail((string) $user['email'], $title, "Halo {$user['name']},\n\n{$msg}\n\nSalam,\nFrom Analytics");
        if (!empty($plan['webhook_alerts'])) {
            AlertService::sendWebhook($ownerId, 'uptime.recovered', [
                'site_id' => $siteId,
                'domain' => $domain,
                'http_code' => $httpCode,
                'latency_ms' => $latencyMs,
            ]);
        }
    }
}
