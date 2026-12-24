<?php
declare(strict_types=1);

namespace From;

/** Langganan, verifikasi pembayaran, webhook idempoten, dan downgrade rule. */
final class Billing
{
    public static function subscription(int $userId): ?array
    {
        return Database::one('SELECT * FROM subscriptions WHERE user_id = ?', [$userId]);
    }

    public static function payments(int $userId, int $limit = 30): array
    {
        return Database::all(
            'SELECT * FROM payment_logs WHERE user_id = ? ORDER BY created_at DESC LIMIT ' . max(1, min(100, $limit)),
            [$userId]
        );
    }

    /**
     * Terapkan perubahan paket + Downgrade Rule (Invariant 6).
     * Saat turun paket dan domain aktif melebihi batas, domain terbaru
     * di-archive secara deterministik (oldest kept), atau mengikuti pilihan
     * $keepSiteIds jika diberikan lewat alur pemilihan domain.
     *
     * @return array{ok:bool,archived:array<int>,message?:string}
     */
    public static function applyPlan(int $userId, string $newPlan, array $keepSiteIds = [], ?string $status = null, ?string $renewalAt = null): array
    {
        $plans = Plans::all();
        if (!isset($plans[$newPlan])) {
            return ['ok' => false, 'archived' => [], 'message' => 'Paket tidak valid.'];
        }
        $user = Database::one('SELECT id, plan_code FROM users WHERE id = ?', [$userId]);
        if (!$user) {
            return ['ok' => false, 'archived' => [], 'message' => 'Pengguna tidak ditemukan.'];
        }
        $oldPlan = (string) $user['plan_code'];
        $isDown = Plans::isDowngrade($oldPlan, $newPlan);
        $limit = (int) $plans[$newPlan]['max_sites'];

        $sites = Database::all(
            'SELECT id, domain FROM sites WHERE user_id = ? AND is_active = 1 ORDER BY created_at ASC, id ASC',
            [$userId]
        );
        $archived = [];
        if ($isDown && count($sites) > $limit) {
            $keep = [];
            if ($keepSiteIds) {
                $keep = array_values(array_unique(array_map('intval', $keepSiteIds)));
                $owned = array_map('intval', array_column($sites, 'id'));
                foreach ($keep as $id) {
                    if (!in_array($id, $owned, true)) {
                        return ['ok' => false, 'archived' => [], 'message' => 'Pilihan domain tidak valid.'];
                    }
                }
                if (count($keep) > $limit) {
                    return ['ok' => false, 'archived' => [], 'message' => "Maksimal {$limit} domain aktif untuk paket ini."];
                }
            } else {
                // Deterministik: pertahankan domain tertua, arsipkan yang terbaru
                $keep = array_map('intval', array_column(array_slice($sites, 0, $limit), 'id'));
            }
            $now = Database::now();
            foreach ($sites as $s) {
                if (!in_array((int) $s['id'], $keep, true)) {
                    Database::q('UPDATE sites SET is_active = 0, archived_at = ? WHERE id = ?', [$now, $s['id']]);
                    $archived[] = ['id' => (int) $s['id'], 'domain' => $s['domain']];
                }
            }
            AuditLog::record('site.auto_archive', [
                'reason' => 'downgrade', 'from' => $oldPlan, 'to' => $newPlan, 'archived' => $archived,
            ], $userId);
        }

        $finalStatus = $status ?: ($newPlan === 'free' ? 'active' : 'past_due');
        Database::q('UPDATE users SET plan_code = ?, updated_at = ? WHERE id = ?', [$newPlan, Database::now(), $userId]);
        Database::q(
            'INSERT INTO subscriptions (user_id, plan_code, status, started_at, renewal_at, last_downgrade_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE plan_code = VALUES(plan_code), status = VALUES(status),
                 renewal_at = VALUES(renewal_at), last_downgrade_at = VALUES(last_downgrade_at),
                 updated_at = VALUES(updated_at)',
            [
                $userId, $newPlan, $finalStatus, Database::now(), $renewalAt,
                $isDown ? Database::now() : null,
            ]
        );
        Usage::syncAfterPlanChange($userId, $newPlan);
        AuditLog::record('billing.plan_change', [
            'from' => $oldPlan, 'to' => $newPlan, 'status' => $finalStatus,
            'archived_count' => count($archived),
        ], $userId);

        return ['ok' => true, 'archived' => $archived];
    }

    /** Dipanggil cron: tandai langganan kedaluwarsa & turunkan ke Free + Downgrade Rule. */
    public static function expireOverdue(): int
    {
        $due = Database::all(
            "SELECT user_id FROM subscriptions
             WHERE status IN ('active','past_due','trial') AND renewal_at IS NOT NULL
               AND renewal_at < CURDATE() AND plan_code <> 'free'
             LIMIT 50"
        );
        $n = 0;
        foreach ($due as $row) {
            $uid = (int) $row['user_id'];
            self::applyPlan($uid, 'free', [], 'expired', null);
            $u = Database::one('SELECT name, email FROM users WHERE id = ?', [$uid]);
            if ($u) {
                $html = Mailer::layout('Langganan Berakhir', '<p>Halo ' . e($u['name']) . ',</p>'
                    . '<p>Langganan From Anda telah berakhir dan otomatis kembali ke paket <strong>Free</strong>.</p>'
                    . '<p>Domain berlebih dari batas 1 domain aktif diarsipkan (dapat dipilih ulang di halaman Domain).</p>');
                Mailer::send($u['email'], 'Langganan From berakhir', $html);
            }
            $n++;
        }
        return $n;
    }

    /** Verifikasi pembayaran manual oleh admin/akun (idempoten via reference_id). */
    public static function verifyManualPayment(int $userId, string $referenceId): array
    {
        $ref = trim($referenceId);
        if ($ref === '' || strlen($ref) > 120) {
            return ['ok' => false, 'message' => 'Referensi pembayaran tidak valid.'];
        }
        $log = Database::one('SELECT * FROM payment_logs WHERE reference_id = ?', [$ref]);
        if (!$log) {
            return ['ok' => false, 'message' => 'Referensi pembayaran tidak ditemukan.'];
        }
        if ((int) $log['user_id'] !== $userId) {
            return ['ok' => false, 'message' => 'Pembayaran bukan milik akun ini.'];
        }
        if ($log['status'] === 'verified') {
            return ['ok' => true, 'already_verified' => true]; // idempoten
        }
        if ($log['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'Status pembayaran tidak dapat diverifikasi.'];
        }
        Database::q('UPDATE payment_logs SET status = ?, updated_at = ? WHERE id = ?', [
            'verified', Database::now(), $log['id'],
        ]);
        $plan = (string) $log['plan_code'];
        self::applyPlan($userId, $plan, [], 'active', gmdate('Y-m-d', strtotime('+30 days')));
        return ['ok' => true];
    }

    /**
     * Webhook gateway pembayaran dengan verifikasi HMAC & idempotensi.
     * Payload: { event, reference_id, email, plan_code, amount, status, signature }
     * Signature = hash_hmac('sha256', raw_body, PAYMENT_WEBHOOK_SECRET)
     */
    public static function handleWebhook(string $rawBody, ?string $signature): array
    {
        $secret = (string) from_config()['payment_webhook_secret'];
        if ($secret === '' || strpos($secret, 'REPLACE_') === 0) {
            return ['ok' => false, 'code' => 500, 'message' => 'Webhook secret belum dikonfigurasi.'];
        }
        if (!$signature || !hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature)) {
            return ['ok' => false, 'code' => 401, 'message' => 'Signature webhook tidak valid.'];
        }
        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            return ['ok' => false, 'code' => 400, 'message' => 'Payload JSON tidak valid.'];
        }
        $ref = (string) ($data['reference_id'] ?? '');
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $plan = (string) ($data['plan_code'] ?? '');
        if ($ref === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !isset(Plans::all()[$plan])) {
            return ['ok' => false, 'code' => 400, 'message' => 'Field wajib tidak valid.'];
        }
        $user = Database::one('SELECT id FROM users WHERE email = ?', [$email]);
        if (!$user) {
            return ['ok' => false, 'code' => 404, 'message' => 'Akun tidak ditemukan.'];
        }
        $uid = (int) $user['id'];
        $event = (string) ($data['event'] ?? 'payment.success');
        $status = (string) ($data['status'] ?? 'verified');

        $existing = Database::one('SELECT * FROM payment_logs WHERE reference_id = ?', [$ref]);
        if ($existing) {
            if ((int) $existing['user_id'] !== $uid) {
                return ['ok' => false, 'code' => 403, 'message' => 'Referensi dimiliki akun lain.'];
            }
            if ($existing['status'] === 'verified' && $status === 'verified') {
                return ['ok' => true, 'duplicate' => true]; // idempoten
            }
            Database::q('UPDATE payment_logs SET status = ?, meta_json = ?, updated_at = ? WHERE id = ?', [
                $status, substr($rawBody, 0, 60000), Database::now(), $existing['id'],
            ]);
        } else {
            Database::insert('payment_logs', [
                'user_id'        => $uid,
                'amount'         => max(0, min(100000000, (int) ($data['amount'] ?? Plans::get($plan)['price']))),
                'plan_code'      => $plan,
                'payment_method' => substr((string) ($data['payment_method'] ?? 'gateway'), 0, 40),
                'reference_id'   => $ref,
                'status'         => $status,
                'meta_json'      => substr($rawBody, 0, 60000),
            ]);
        }
        if ($event === 'payment.success' || $status === 'verified') {
            self::applyPlan($uid, $plan, [], 'active', gmdate('Y-m-d', strtotime('+30 days')));
        }
        return ['ok' => true, 'duplicate' => false];
    }
}
