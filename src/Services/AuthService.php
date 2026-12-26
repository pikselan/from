<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\Database;
use From\Core\Logger;
use From\Core\RateLimiter;
use From\Core\Response;

final class AuthService
{
    /**
     * Register a new SaaS tenant account (Free plan by default, or optional 14-day trial).
     * @return array{ok: bool, error?: string, user_id?: int}
     */
    public static function register(string $name, string $email, string $password, string $startPlan = 'free'): array
    {
        $name = trim($name);
        $email = strtolower(trim($email));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            return ['ok' => false, 'error' => 'Nama harus antara 2 hingga 120 karakter.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
            return ['ok' => false, 'error' => 'Alamat email tidak valid.'];
        }
        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Password minimal 8 karakter.'];
        }

        $exists = Database::fetchOne('SELECT id FROM users WHERE email = ?', [$email]);
        if ($exists !== null) {
            return ['ok' => false, 'error' => 'Email sudah terdaftar. Silakan masuk atau gunakan reset password.'];
        }

        $now = Database::nowUtc();
        $hash = password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
        $validStart = in_array($startPlan, ['free', 'starter', 'premium'], true) ? $startPlan : 'free';
        $subStatus = $validStart === 'free' ? 'active' : 'trial';

        Database::execute(
            'INSERT INTO users (name, email, password_hash, plan_code, status, digest_frequency, self_excluded, is_admin, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, \'active\', ?, 0, 0, ?, ?, ?)',
            [$name, $email, $hash, $validStart, $validStart === 'free' ? 'none' : 'weekly', $now, $now, $now]
        );
        $userId = Database::lastInsertId();
        SubscriptionService::changePlan($userId, $validStart, $subStatus);

        // Accept pending team invitations for this email
        self::linkPendingTeamInvites($userId, $email);

        AuditLogger::log($userId, 'user.registered', ['email' => $email, 'plan' => $validStart]);
        self::startUserSession($userId);

        return ['ok' => true, 'user_id' => $userId];
    }

    /**
     * Authenticate user by email & password with rate limiting and session regeneration.
     * @return array{ok: bool, error?: string, user_id?: int}
     */
    public static function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $rate = RateLimiter::attempt('login', $email . '|' . self::safeIp(), 10, 900);
        if (!$rate['allowed']) {
            return ['ok' => false, 'error' => 'Terlalu banyak percobaan login. Coba lagi dalam ' . ceil($rate['retry_after'] / 60) . ' menit.'];
        }

        $user = Database::fetchOne('SELECT * FROM users WHERE email = ?', [$email]);
        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            AuditLogger::log($user !== null ? (int) $user['id'] : null, 'user.login_failed', ['email' => $email]);
            return ['ok' => false, 'error' => 'Email atau password tidak sesuai.'];
        }
        if ($user['status'] !== 'active') {
            return ['ok' => false, 'error' => 'Akun Anda sedang dinonaktifkan. Hubungi dukungan.'];
        }

        $userId = (int) $user['id'];
        self::linkPendingTeamInvites($userId, $email);
        SubscriptionService::ensureUserBilling($userId);
        AuditLogger::log($userId, 'user.login', ['email' => $email]);
        self::startUserSession($userId);

        return ['ok' => true, 'user_id' => $userId];
    }

    public static function loginDemo(): int
    {
        $email = 'demo@from.app';
        $user = Database::fetchOne('SELECT id FROM users WHERE email = ?', [$email]);
        if ($user === null) {
            throw new \RuntimeException('Akun demo belum diinisialisasi.');
        }
        $userId = (int) $user['id'];
        SubscriptionService::ensureUserBilling($userId);
        AuditLogger::log($userId, 'user.login_demo', ['email' => $email]);
        self::startUserSession($userId);
        return $userId;
    }

    public static function logout(): void
    {
        $uid = self::currentUserId();
        if ($uid !== null) {
            AuditLogger::log($uid, 'user.logout');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
            }
            session_destroy();
        }
    }

    public static function currentUserId(): ?int
    {
        if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['user_id'])) {
            return null;
        }
        return (int) $_SESSION['user_id'];
    }

    /**
     * Return authenticated user record enriched with effective tenant owner ID (for Premium team members)
     * and current billing/plan metadata.
     * @return array<string, mixed>|null
     */
    public static function currentUser(): ?array
    {
        $uid = self::currentUserId();
        if ($uid === null) {
            return null;
        }
        $user = Database::fetchOne('SELECT * FROM users WHERE id = ? AND status = \'active\'', [$uid]);
        if ($user === null) {
            return null;
        }

        // Determine effective tenant owner ID (self, or Premium team owner if active member)
        $ownerId = $uid;
        $teamRole = 'owner';
        $membership = Database::fetchOne(
            'SELECT owner_user_id, role FROM team_members WHERE member_user_id = ? AND status = \'active\' ORDER BY id ASC LIMIT 1',
            [$uid]
        );
        if ($membership !== null) {
            $ownerId = (int) $membership['owner_user_id'];
            $teamRole = (string) $membership['role'];
            $ownerUser = Database::fetchOne('SELECT * FROM users WHERE id = ?', [$ownerId]);
            if ($ownerUser !== null) {
                $billing = SubscriptionService::ensureUserBilling($ownerId);
                $user['tenant_owner_id'] = $ownerId;
                $user['team_role'] = $teamRole;
                $user['tenant_user'] = $ownerUser;
                $user['billing'] = $billing;
                return $user;
            }
        }

        $billing = SubscriptionService::ensureUserBilling($ownerId);
        $user['tenant_owner_id'] = $ownerId;
        $user['team_role'] = $teamRole;
        $user['tenant_user'] = $user;
        $user['billing'] = $billing;
        return $user;
    }

    /**
     * Authenticate via Bearer Read-Only API Key (Premium feature) for GET API endpoints.
     * Returns array{user: array<string, mixed>, api_key_id: int, read_only: true} or null.
     * @return array<string, mixed>|null
     */
    public static function authenticateReadOnlyApiKey(): ?array
    {
        $authHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($authHeader === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            $authHeader = (string) ($headers['Authorization'] ?? $headers['authorization'] ?? '');
        }
        if (!preg_match('/^Bearer\s+(from_ro_[a-zA-Z0-9]{24,64})$/', trim($authHeader), $m)) {
            return null;
        }
        $rawKey = $m[1];
        $keyHash = hash('sha256', $rawKey);
        $row = Database::fetchOne(
            'SELECT id, user_id FROM api_keys WHERE key_hash = ? AND revoked_at IS NULL',
            [$keyHash]
        );
        if ($row === null) {
            return null;
        }
        $userId = (int) $row['user_id'];
        $billing = SubscriptionService::ensureUserBilling($userId);
        if (empty($billing['plan']['api_key'])) {
            return null;
        }
        Database::execute('UPDATE api_keys SET last_used_at = ? WHERE id = ?', [Database::nowUtc(), (int) $row['id']]);
        $user = Database::fetchOne('SELECT * FROM users WHERE id = ?', [$userId]);
        if ($user === null) {
            return null;
        }
        $user['tenant_owner_id'] = $userId;
        $user['team_role'] = 'api_readonly';
        $user['tenant_user'] = $user;
        $user['billing'] = $billing;

        return [
            'user' => $user,
            'api_key_id' => (int) $row['id'],
            'read_only' => true,
        ];
    }

    /**
     * True when the (session) user holds the superadmin flag (users.is_admin = 1).
     * Pass an explicit record to check a specific user instead of the session user.
     * @param array<string, mixed>|null $user
     */
    public static function isAdmin(?array $user = null): bool
    {
        $record = $user ?? self::currentUser();
        return $record !== null && (int) ($record['is_admin'] ?? 0) === 1;
    }

    /**
     * Require authenticated user for API endpoints or respond with 401 JSON error.
     * @return array<string, mixed>
     */
    public static function requireApiUser(): array
    {
        $user = self::currentUser();
        if ($user === null) {
            Response::error('UNAUTHORIZED', 'Sesi login diperlukan. Silakan masuk terlebih dahulu.', 401);
        }
        return $user;
    }

    /**
     * Request password reset link (stores SHA-256 token hash, 30 min expiry).
     * @return array{ok: bool, message: string, dev_reset_url?: string}
     */
    public static function requestPasswordReset(string $email, string $appUrl): array
    {
        $email = strtolower(trim($email));
        $rate = RateLimiter::attempt('pwreset', $email . '|' . self::safeIp(), 5, 900);
        if (!$rate['allowed']) {
            return ['ok' => false, 'message' => 'Terlalu banyak permintaan reset password. Coba lagi beberapa menit lagi.'];
        }

        $user = Database::fetchOne('SELECT id, name, email FROM users WHERE email = ?', [$email]);
        $genericMsg = 'Jika email terdaftar di From, instruksi reset password telah dikirim (berlaku 30 menit).';
        if ($user === null) {
            return ['ok' => true, 'message' => $genericMsg];
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $now = Database::nowUtc();
        $expires = Database::dateAddUtc($now, '+30 minutes');

        Database::execute('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [$now, (int) $user['id']]);
        Database::execute(
            'INSERT INTO password_resets (user_id, token_hash, expires_at, used_at, created_at) VALUES (?, ?, ?, NULL, ?)',
            [(int) $user['id'], $tokenHash, $expires, $now]
        );

        $resetUrl = rtrim($appUrl, '/') . '/reset-password?token=' . urlencode($token);
        Logger::info('auth', 'Password reset requested', ['user_id' => (int) $user['id'], 'reset_url' => $resetUrl]);
        AuditLogger::log((int) $user['id'], 'user.password_reset_requested', ['email' => $email]);

        $result = ['ok' => true, 'message' => $genericMsg];
        if (Config::get('app.debug') || Config::get('mail.transport') === 'log') {
            $result['dev_reset_url'] = $resetUrl;
        }
        return $result;
    }

    /**
     * Complete password reset using one-time token.
     * @return array{ok: bool, error?: string}
     */
    public static function resetPassword(string $token, string $newPassword): array
    {
        if (strlen($newPassword) < 8) {
            return ['ok' => false, 'error' => 'Password baru minimal 8 karakter.'];
        }
        $tokenHash = hash('sha256', trim($token));
        $now = Database::nowUtc();
        $row = Database::fetchOne(
            'SELECT id, user_id, expires_at FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ?',
            [$tokenHash, $now]
        );
        if ($row === null) {
            return ['ok' => false, 'error' => 'Token reset password tidak valid atau sudah kedaluwarsa.'];
        }

        $hash = password_hash($newPassword, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
        Database::execute('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [$hash, $now, (int) $row['user_id']]);
        Database::execute('UPDATE password_resets SET used_at = ? WHERE id = ?', [$now, (int) $row['id']]);
        AuditLogger::log((int) $row['user_id'], 'user.password_reset_completed');
        return ['ok' => true];
    }

    /**
     * Change password while authenticated (logged to audit_logs).
     * @return array{ok: bool, error?: string}
     */
    public static function changePassword(int $userId, string $currentPassword, string $newPassword): array
    {
        if (strlen($newPassword) < 8) {
            return ['ok' => false, 'error' => 'Password baru minimal 8 karakter.'];
        }
        $user = Database::fetchOne('SELECT id, password_hash FROM users WHERE id = ?', [$userId]);
        if ($user === null || !password_verify($currentPassword, (string) $user['password_hash'])) {
            return ['ok' => false, 'error' => 'Password saat ini tidak sesuai.'];
        }
        $now = Database::nowUtc();
        $hash = password_hash($newPassword, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
        Database::execute('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [$hash, $now, $userId]);
        AuditLogger::log($userId, 'user.password_changed');
        return ['ok' => true];
    }

    private static function startUserSession(int $userId): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
            $_SESSION['user_id'] = $userId;
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    private static function linkPendingTeamInvites(int $userId, string $email): void
    {
        Database::execute(
            'UPDATE team_members SET member_user_id = ?, status = \'active\' WHERE invited_email = ? AND status = \'pending\' AND member_user_id IS NULL',
            [$userId, $email]
        );
    }

    private static function safeIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }
}
