<?php
declare(strict_types=1);

namespace From;

final class Auth
{
    public static function register(string $name, string $email, string $password): array
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            return ['ok' => false, 'message' => 'Nama harus 2–120 karakter.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
            return ['ok' => false, 'message' => 'Alamat email tidak valid.'];
        }
        if (strlen($password) < 8 || strlen($password) > 128) {
            return ['ok' => false, 'message' => 'Kata sandi minimal 8 karakter.'];
        }
        if (Database::scalar('SELECT 1 FROM users WHERE email = ?', [$email])) {
            return ['ok' => false, 'message' => 'Email sudah terdaftar. Silakan masuk atau reset kata sandi.'];
        }
        $id = Database::insert('users', [
            'name'          => $name,
            'email'         => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'plan_code'     => 'free',
            'status'        => 'active',
        ]);
        Database::insert('subscriptions', [
            'user_id'    => $id,
            'plan_code'  => 'free',
            'status'     => 'trial',
            'started_at' => Database::now(),
            'renewal_at' => gmdate('Y-m-d', strtotime('+14 days')),
        ]);
        Database::insert('usage_monthly', [
            'user_id' => $id,
            'period'  => Database::month(),
        ]);
        AuditLog::record('user.register', ['email' => $email], $id);
        self::login($email, $password); // langsung masuk
        return ['ok' => true, 'user_id' => $id];
    }

    public static function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $key = 'login:' . substr(hash('sha256', $email), 0, 24);
        if (!Security::rateLimit($key, 8, 300)) {
            return ['ok' => false, 'message' => 'Terlalu banyak percobaan masuk. Tunggu 5 menit.'];
        }
        $user = Database::one('SELECT * FROM users WHERE email = ?', [$email]);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            return ['ok' => false, 'message' => 'Email atau kata sandi salah.'];
        }
        if ($user['status'] !== 'active') {
            return ['ok' => false, 'message' => 'Akun dinonaktifkan. Hubungi administrator.'];
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Database::q('UPDATE users SET password_hash = ? WHERE id = ?', [
                password_hash($password, PASSWORD_DEFAULT), $user['id'],
            ]);
        }
        Session::start();
        Session::regenerate();
        $_SESSION['user_id'] = (int) $user['id'];
        Session::bindUser((int) $user['id']);
        AuditLog::record('user.login', [], (int) $user['id']);
        return ['ok' => true];
    }

    public static function logout(): void
    {
        Session::start();
        if (!empty($_SESSION['user_id'])) {
            AuditLog::record('user.logout', [], (int) $_SESSION['user_id']);
        }
        $id = hash('sha256', (string) session_id());
        $_SESSION = [];
        setcookie(session_name(), '', [
            'expires'  => time() - 3600,
            'path'     => from_config()['cookie_path'],
            'secure'   => (bool) from_config()['cookie_secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        Database::q('DELETE FROM sessions WHERE id = ?', [$id]);
        session_destroy();
    }

    public static function requestReset(string $email): bool
    {
        $email = strtolower(trim($email));
        if (!Security::rateLimit('reset:' . substr(hash('sha256', $email), 0, 24), 3, 900)) {
            return false;
        }
        $user = Database::one('SELECT id, name, email FROM users WHERE email = ?', [$email]);
        if (!$user) {
            return true; // tidak membocorkan keberadaan akun
        }
        Database::q('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL', [$user['id']]);
        $raw = Security::randomToken(32);
        Database::insert('password_resets', [
            'user_id'    => $user['id'],
            'token_hash' => hash('sha256', $raw),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);
        $link = from_url('reset/' . $raw);
        $html = Mailer::layout('Reset Kata Sandi', '<p>Halo ' . e($user['name']) . ',</p>'
            . '<p>Gunakan tautan berikut untuk mengatur ulang kata sandi From Anda (berlaku 1 jam):</p>'
            . '<p><a href="' . e($link) . '" style="display:inline-block;background:#4f46e5;color:#fff;'
            . 'padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Atur Ulang Kata Sandi</a></p>'
            . '<p style="color:#64748b;font-size:12px;">Jika Anda tidak meminta ini, abaikan email ini.</p>');
        Mailer::send($user['email'], 'Reset kata sandi From', $html, 'Atur ulang kata sandi: ' . $link);
        AuditLog::record('user.password_reset_request', [], (int) $user['id']);
        return true;
    }

    public static function resetPassword(string $token, string $password): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return ['ok' => false, 'message' => 'Token tidak valid.'];
        }
        if (strlen($password) < 8 || strlen($password) > 128) {
            return ['ok' => false, 'message' => 'Kata sandi minimal 8 karakter.'];
        }
        $row = Database::one(
            'SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?',
            [hash('sha256', $token), Database::now()]
        );
        if (!$row) {
            return ['ok' => false, 'message' => 'Token kedaluwarsa atau sudah dipakai.'];
        }
        $uid = (int) $row['user_id'];
        Database::q('UPDATE users SET password_hash = ? WHERE id = ?', [
            password_hash($password, PASSWORD_DEFAULT), $uid,
        ]);
        Database::q('UPDATE password_resets SET used_at = ? WHERE id = ?', [Database::now(), $row['id']]);
        Database::q('DELETE FROM sessions WHERE user_id = ?', [$uid]);
        AuditLog::record('user.password_reset', ['via' => 'token'], $uid);
        return ['ok' => true];
    }

    public static function changePassword(int $userId, string $current, string $new): array
    {
        $user = Database::one('SELECT password_hash FROM users WHERE id = ?', [$userId]);
        if (!$user || !password_verify($current, $user['password_hash'])) {
            return ['ok' => false, 'message' => 'Kata sandi saat ini salah.'];
        }
        if (strlen($new) < 8 || strlen($new) > 128) {
            return ['ok' => false, 'message' => 'Kata sandi baru minimal 8 karakter.'];
        }
        Database::q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $userId]);
        AuditLog::record('user.password_change', [], $userId);
        return ['ok' => true];
    }

    /** @return array<string,mixed>|null user + subscription + plan config */
    public static function current(): ?array
    {
        Session::start();
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) {
            return null;
        }
        $u = Database::one(
            'SELECT u.*, s.status AS sub_status, s.renewal_at, s.grace_until AS sub_grace_until,
                    s.last_downgrade_at, um.pageviews AS pv_used, um.grace_until AS usage_grace_until,
                    um.grace_notified_at, um.paused_at, um.period AS usage_period
             FROM users u
             LEFT JOIN subscriptions s ON s.user_id = u.id
             LEFT JOIN usage_monthly um ON um.user_id = u.id AND um.period = ?
             WHERE u.id = ?',
            [Database::month(), $uid]
        );
        if (!$u || $u['status'] !== 'active') {
            return null;
        }
        $u['plan'] = Plans::get($u['plan_code']);
        $u['team_owner_ids'] = array_map('intval', array_column(
            Database::all('SELECT owner_user_id FROM team_members WHERE member_user_id = ?', [$uid]),
            'owner_user_id'
        ));
        $_SESSION['team_owner_ids'] = $u['team_owner_ids'];
        return $u;
    }

    public static function requireUser(): array
    {
        $u = self::current();
        if (!$u) {
            redirect('login');
        }
        return $u;
    }
}
