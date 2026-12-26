<?php
declare(strict_types=1);

namespace From;

/** Autentikasi API: session (dashboard) atau read-only API key (Premium). */
final class ApiAuth
{
    public static function user(bool $allowKey = true): array
    {
        $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+([A-Za-z0-9_-]{40,80})$/i', $auth, $m)) {
            if (!$allowKey) {
                api_error(403, 'API key bersifat read-only.');
            }
            $row = Database::one(
                'SELECT ak.id, ak.user_id, u.plan_code FROM api_keys ak JOIN users u ON u.id = ak.user_id
                 WHERE ak.key_hash = ? AND ak.revoked_at IS NULL',
                [hash('sha256', $m[1])]
            );
            if (!$row || !Plans::allows((string) $row['plan_code'], 'read_api')) {
                api_error(401, 'API key tidak valid atau paket tidak mendukung akses API.');
            }
            Database::q('UPDATE api_keys SET last_used_at = ? WHERE id = ?', [Database::now(), $row['id']]);
            $user = Database::one('SELECT * FROM users WHERE id = ?', [$row['user_id']]);
            if (!$user || $user['status'] !== 'active') {
                api_error(401, 'Akun tidak aktif.');
            }
            $user['plan'] = Plans::get((string) $user['plan_code']);
            $user['via_api_key'] = true;
            return $user;
        }
        $user = Auth::current();
        if (!$user) {
            api_error(401, 'Autentikasi diperlukan.');
        }
        $user['via_api_key'] = false;
        return $user;
    }
}
