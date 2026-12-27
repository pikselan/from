<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Database;
use From\Core\I18n;

/**
 * AlertRuleService — aturan alert berbasis ambang yang dievaluasi cron tiap 5 menit.
 *
 * Tipe: traffic_drop (%), traffic_spike (%), not_found_spike (jumlah), quota_threshold (%).
 */
final class AlertRuleService
{
    public const TYPES = [
        'traffic_drop' => 'Traffic drop (%)',
        'traffic_spike' => 'Traffic spike (%)',
        'not_found_spike' => '404 spike (count)',
        'quota_threshold' => 'Quota used (%)',
    ];

    public static function listForOwner(int $ownerId, int $limit = 25): array
    {
        return Database::fetchAll(
            'SELECT r.id, r.site_id, r.rule_type, r.threshold, r.window_minutes, r.channel, r.is_active, r.last_triggered_at,
                    s.domain AS site_domain
             FROM alert_rules r LEFT JOIN sites s ON s.id = r.site_id
             WHERE r.user_id = ? ORDER BY r.id DESC LIMIT ' . max(1, $limit),
            [$ownerId]
        );
    }

    /** @return array{ok: bool, error?: string} */
    public static function create(int $ownerId, int $siteId, string $ruleType, float $threshold, int $windowMinutes, string $channel): array
    {
        if (!array_key_exists($ruleType, self::TYPES)) {
            return ['ok' => false, 'error' => I18n::t('Unknown rule type.')];
        }
        $site = Database::fetchOne('SELECT id FROM sites WHERE id = ? AND user_id = ?', [$siteId, $ownerId]);
        if ($site === null) {
            return ['ok' => false, 'error' => I18n::t('Domain not found.')];
        }
        $windowMinutes = max(5, min(1440, $windowMinutes));
        $threshold = max(0.1, min(1000000, $threshold));
        $channel = in_array($channel, ['email', 'inapp', 'both'], true) ? $channel : 'both';
        $count = (int) Database::fetchValue('SELECT COUNT(*) FROM alert_rules WHERE user_id = ?', [$ownerId]);
        if ($count >= 30) {
            return ['ok' => false, 'error' => 'Maksimal 30 aturan alert per akun.'];
        }
        Database::execute(
            'INSERT INTO alert_rules (site_id, user_id, rule_type, threshold, window_minutes, channel, is_active, last_triggered_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 1, NULL, ?)',
            [$siteId, $ownerId, $ruleType, $threshold, $windowMinutes, $channel, Database::nowUtc()]
        );
        AuditLogger::log($ownerId, 'alert_rule.created', ['site_id' => $siteId, 'rule_type' => $ruleType, 'threshold' => $threshold]);
        return ['ok' => true];
    }

    public static function delete(int $ownerId, int $id): bool
    {
        $deleted = Database::execute('DELETE FROM alert_rules WHERE id = ? AND user_id = ?', [$id, $ownerId]);
        if ($deleted > 0) {
            AuditLogger::log($ownerId, 'alert_rule.deleted', ['rule_id' => $id]);
        }
        return $deleted > 0;
    }

    /**
     * Evaluasi semua aturan aktif (dipanggil cron).
     * @return array{evaluated: int, triggered: int}
     */
    public static function evaluate(): array
    {
        $rules = Database::fetchAll('SELECT * FROM alert_rules WHERE is_active = 1 LIMIT 200');
        $triggered = 0;
        foreach ($rules as $rule) {
            if (self::shouldTrigger($rule)) {
                $triggered++;
                self::fire($rule);
            }
        }
        return ['evaluated' => count($rules), 'triggered' => $triggered];
    }

    /** @param array<string, mixed> $rule */
    private static function shouldTrigger(array $rule): bool
    {
        $siteId = (int) $rule['site_id'];
        $window = max(5, (int) $rule['window_minutes']);
        $now = time();
        $currentStart = gmdate('Y-m-d H:i:s', $now - ($window * 60));
        $previousStart = gmdate('Y-m-d H:i:s', $now - ($window * 120));
        $nowUtc = gmdate('Y-m-d H:i:s');

        switch ((string) $rule['rule_type']) {
            case 'traffic_drop':
            case 'traffic_spike':
                $current = (int) Database::fetchValue(
                    "SELECT COUNT(*) FROM raw_events WHERE site_id = ? AND event_type = 'pageview' AND created_at >= ?",
                    [$siteId, $currentStart]
                );
                $previous = (int) Database::fetchValue(
                    "SELECT COUNT(*) FROM raw_events WHERE site_id = ? AND event_type = 'pageview' AND created_at >= ? AND created_at < ?",
                    [$siteId, $previousStart, $currentStart]
                );
                if ($previous < 5) {
                    return false;
                }
                $delta = (($current - $previous) / $previous) * 100;
                return (string) $rule['rule_type'] === 'traffic_drop'
                    ? $delta <= -abs((float) $rule['threshold'])
                    : $delta >= abs((float) $rule['threshold']);

            case 'not_found_spike':
                $count = (int) Database::fetchValue(
                    "SELECT COUNT(*) FROM raw_events WHERE site_id = ? AND event_type = '404' AND created_at >= ?",
                    [$siteId, $currentStart]
                );
                return $count >= (float) $rule['threshold'];

            case 'quota_threshold':
                $owner = (int) $rule['user_id'];
                $billing = SubscriptionService::ensureUserBilling($owner);
                $limit = (int) ($billing['usage']['quota_limit'] ?? 0);
                $used = (int) ($billing['usage']['pageviews_count'] ?? 0);
                return $limit > 0 && (($used / $limit) * 100) >= (float) $rule['threshold'];

            default:
                unset($nowUtc);
                return false;
        }
    }

    /** @param array<string, mixed> $rule */
    private static function fire(array $rule): void
    {
        $ownerId = (int) $rule['user_id'];
        $siteId = (int) $rule['site_id'];
        $last = (string) ($rule['last_triggered_at'] ?? '');
        if ($last !== '' && (time() - strtotime($last . ' UTC')) < 900) {
            return;
        }
        $label = self::TYPES[(string) $rule['rule_type']] ?? (string) $rule['rule_type'];
        $domain = (string) (Database::fetchValue('SELECT domain FROM sites WHERE id = ?', [$siteId]) ?? 'domain');
        $threshold = rtrim(rtrim(number_format((float) $rule['threshold'], 2, '.', ''), '0'), '.');
        $title = 'Alert: ' . $label . ' — ' . $domain;
        $body = I18n::t('Rule ":rule" with threshold :threshold triggered at :time UTC for domain :domain.', [
            'rule' => $label,
            'threshold' => $threshold,
            'time' => gmdate('Y-m-d H:i'),
            'domain' => $domain,
        ]);

        if ((string) $rule['channel'] !== 'email') {
            NotificationService::push($ownerId, $siteId, 'alert_rule', 'warning', $title, $body);
        }
        if ((string) $rule['channel'] !== 'inapp') {
            $email = (string) (Database::fetchValue('SELECT email FROM users WHERE id = ?', [$ownerId]) ?? '');
            if ($email !== '') {
                MailService::queue($email, $title, MailService::template($title, $body, 'Buka dashboard', SettingsService::appUrl() . '/app?site_id=' . $siteId));
            }
        }
        NotificationService::broadcast($title, $body);
        Database::execute('UPDATE alert_rules SET last_triggered_at = ? WHERE id = ?', [Database::nowUtc(), (int) $rule['id']]);
    }
}
