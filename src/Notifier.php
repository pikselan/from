<?php
declare(strict_types=1);

namespace From;

/** Alert email & webhook terenkripsi dengan cooldown anti-spam + SSRF guard. */
final class Notifier
{
    public static function send(int $userId, string $kind, string $title, string $message, ?int $siteId = null, array $payload = [], ?int $cooldownMin = null): void
    {
        $user = Database::one('SELECT id, name, email, plan_code, webhook_url_enc FROM users WHERE id = ?', [$userId]);
        if (!$user) return;
        $cooldown = max(5, (int) ($cooldownMin ?? from_config()['alert_cooldown_min']));
        $slot = (int) floor(time() / ($cooldown * 60));
        $dedupe = substr(hash('sha256', $kind . '|' . (int) $siteId . '|' . $slot), 0, 180);

        $exists = Database::scalar(
            'SELECT 1 FROM alert_deliveries WHERE channel = ? AND kind = ? AND dedupe_key = ?',
            ['email', $kind, $dedupe]
        );
        if (!$exists) {
            $html = Mailer::layout($title, '<p>Halo ' . e($user['name']) . ',</p><p>' . nl2br(e($message)) . '</p>');
            if (Mailer::send((string) $user['email'], $title, $html)) {
                Database::q(
                    'INSERT IGNORE INTO alert_deliveries (user_id, site_id, channel, kind, dedupe_key) VALUES (?, ?, ?, ?, ?)',
                    [$userId, $siteId, 'email', $kind, $dedupe]
                );
            }
        }

        // Webhook (Premium) — URL dienkripsi AES-256-GCM & tetap melewati SSRF guard
        if (!empty($user['webhook_url_enc']) && Plans::allows((string) $user['plan_code'], 'webhook_alerts')) {
            $url = Security::decrypt((string) $user['webhook_url_enc']);
            if ($url && filter_var($url, FILTER_VALIDATE_URL)) {
                $whDedupe = substr(hash('sha256', $kind . '|' . (int) $siteId . '|' . $slot), 0, 180);
                $sent = Database::scalar(
                    'SELECT 1 FROM alert_deliveries WHERE channel = ? AND kind = ? AND dedupe_key = ?',
                    ['webhook', $kind, $whDedupe]
                );
                if (!$sent) {
                    $body = json_encode(array_merge([
                        'event' => $kind, 'title' => $title, 'message' => $message, 'time' => Database::now(),
                    ], $payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $res = Security::httpProbe($url, 'POST', ['Content-Type: application/json'], [
                        'total_timeout' => 5, 'connect_timeout' => 3, 'max_bytes' => 65536, 'max_redirects' => 1,
                    ]);
                    if ($res['status'] >= 200 && $res['status'] < 300) {
                        Database::q(
                            'INSERT IGNORE INTO alert_deliveries (user_id, site_id, channel, kind, dedupe_key) VALUES (?, ?, ?, ?, ?)',
                            [$userId, $siteId, 'webhook', $kind, $whDedupe]
                        );
                    } else {
                        from_log('Webhook gagal [' . $kind . ']: ' . (string) $res['error'] . ' HTTP ' . $res['status'], 'warning');
                    }
                }
            }
        }
    }
}
