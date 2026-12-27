<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Config;
use From\Core\I18n;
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
            return ['ok' => false, 'error' => I18n::t('Your name must be between 2 and 120 characters.')];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
            return ['ok' => false, 'error' => I18n::t('That email address is not valid.')];
        }
        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => I18n::t('Password must be at least 8 characters.')];
        }

        $exists = Database::fetchOne('SELECT id FROM users WHERE email = ?', [$email]);
        if ($exists !== null) {
            return ['ok' => false, 'error' => I18n::t('That email is already registered. Sign in or use password reset.')];
        }

        $now = Database::nowUtc();
        $requireVerification = (string) SettingsService::get('email.require_verification', '0') === '1';
        $hash = password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
        $validStart = in_array($startPlan, ['free', 'starter', 'premium'], true) ? $startPlan : 'free';
        if ($validStart !== 'free' && (string) SettingsService::get('billing.trial_enabled', '1') !== '1') {
            // Uji coba paket berbayar dimatikan operator -> mulai dari Free.
            $validStart = 'free';
        }
        $subStatus = $validStart === 'free' ? 'active' : 'trial';

        Database::execute(
            'INSERT INTO users (name, email, password_hash, plan_code, status, digest_frequency, self_excluded, is_admin, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, \'active\', ?, 0, 0, ?, ?, ?)',
            [$name, $email, $hash, $validStart, $validStart === 'free' ? 'none' : 'weekly', $requireVerification ? null : $now, $now, $now]
        );
        $userId = Database::lastInsertId();
        // Memilih paket berbayar saat mendaftar = memakai uji coba gratis sekali pakai.
        $trialDays = $validStart === 'free' ? null : SubscriptionService::trialDays();
        SubscriptionService::changePlan($userId, $validStart, $subStatus, null, $trialDays);
        if ($validStart !== 'free') {
            Database::execute('UPDATE users SET trial_used_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $userId]);
        }

        // Accept pending team invitations for this email
        self::linkPendingTeamInvites($userId, $email);

        AuditLogger::log($userId, 'user.registered', ['email' => $email, 'plan' => $validStart]);

        if ($requireVerification) {
            self::requestEmailVerification($userId);
            return ['ok' => true, 'user_id' => $userId, 'verify_required' => true];
        }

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
            return ['ok' => false, 'error' => I18n::t('Too many sign-in attempts. Try again in :minutes minutes.', ['minutes' => (int) ceil($rate['retry_after'] / 60)])];
        }

        $user = Database::fetchOne('SELECT * FROM users WHERE email = ?', [$email]);
        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            AuditLogger::log($user !== null ? (int) $user['id'] : null, 'user.login_failed', ['email' => $email]);
            return ['ok' => false, 'error' => I18n::t('Incorrect email or password.')];
        }
        if ($user['status'] !== 'active') {
            return ['ok' => false, 'error' => I18n::t('Your account is suspended. Contact support.')];
        }

        $userId = (int) $user['id'];
        if ((string) SettingsService::get('email.require_verification', '0') === '1' && empty($user['email_verified_at'])) {
            return ['ok' => false, 'error' => I18n::t('Your email is not verified yet. Check your inbox for the verification link.'), 'needs_verification' => true];
        }

        if ((int) ($user['totp_enabled'] ?? 0) === 1) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_regenerate_id(true);
                $_SESSION['totp_pending_id'] = $userId;
                $_SESSION['totp_pending_until'] = time() + 300;
            }
            AuditLogger::log($userId, 'user.login_totp_pending');
            return ['ok' => true, 'user_id' => $userId, 'totp_required' => true];
        }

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
            throw new \RuntimeException(I18n::t('The demo account is not initialised yet.'));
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
        $dbEpoch = (int) ($user['session_epoch'] ?? 0);
        if (array_key_exists('session_epoch', $_SESSION)) {
            if ((int) $_SESSION['session_epoch'] !== $dbEpoch) {
                self::logout();
                return null;
            }
        } else {
            $_SESSION['session_epoch'] = $dbEpoch;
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
            Response::error('UNAUTHORIZED', I18n::t('A login session is required. Please sign in first.'), 401);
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
            return ['ok' => false, 'error' => I18n::t('The new password must be at least 8 characters.')];
        }
        $tokenHash = hash('sha256', trim($token));
        $now = Database::nowUtc();
        $row = Database::fetchOne(
            'SELECT id, user_id, expires_at FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ?',
            [$tokenHash, $now]
        );
        if ($row === null) {
            return ['ok' => false, 'error' => I18n::t('The password reset token is invalid or has expired.')];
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
            return ['ok' => false, 'error' => I18n::t('The new password must be at least 8 characters.')];
        }
        $user = Database::fetchOne('SELECT id, password_hash FROM users WHERE id = ?', [$userId]);
        if ($user === null || !password_verify($currentPassword, (string) $user['password_hash'])) {
            return ['ok' => false, 'error' => I18n::t('The current password is incorrect.')];
        }
        $now = Database::nowUtc();
        $hash = password_hash($newPassword, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
        Database::execute('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [$hash, $now, $userId]);
        AuditLogger::log($userId, 'user.password_changed');
        return ['ok' => true];
    }

    /**
     * Kirim (atau kirim ulang) tautan verifikasi email.
     * @return array{ok: bool, error?: string, dev_url?: string}
     */
    public static function requestEmailVerification(int $userId): array
    {
        $user = Database::fetchOne('SELECT id, name, email, email_verified_at FROM users WHERE id = ?', [$userId]);
        if ($user === null) {
            return ['ok' => false, 'error' => I18n::t('User not found.')];
        }
        if (!empty($user['email_verified_at'])) {
            return ['ok' => false, 'error' => I18n::t('This email is already verified.')];
        }
        $token = bin2hex(random_bytes(32));
        $now = Database::nowUtc();
        Database::execute('UPDATE email_verifications SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [$now, $userId]);
        Database::execute(
            'INSERT INTO email_verifications (user_id, token_hash, expires_at, used_at, created_at) VALUES (?, ?, ?, NULL, ?)',
            [$userId, hash('sha256', $token), Database::dateAddUtc($now, '+48 hours'), $now]
        );
        $url = rtrim(SettingsService::appUrl(), '/') . '/verify-email?token=' . urlencode($token);
        $body = MailService::template(
            'Verifikasi email ' . SettingsService::appName(),
            'Halo ' . (string) $user['name'] . ",\n\nKlik tautan berikut untuk memverifikasi alamat email Anda. Tautan berlaku 48 jam.",
            'Verifikasi email',
            $url
        );
        MailService::send((string) $user['email'], 'Verifikasi email ' . SettingsService::appName(), $body);
        Logger::info('auth', 'Email verification requested', ['user_id' => $userId]);
        $result = ['ok' => true];
        if (MailService::transport() === 'log') {
            $result['dev_url'] = $url;
        }
        return $result;
    }

    /** @return array{ok: bool, error?: string} */
    public static function verifyEmail(string $token): array
    {
        $token = trim($token);
        if ($token === '') {
            return ['ok' => false, 'error' => I18n::t('The verification token is missing.')];
        }
        $row = Database::fetchOne(
            'SELECT id, user_id FROM email_verifications WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ?',
            [hash('sha256', $token), Database::nowUtc()]
        );
        if ($row === null) {
            return ['ok' => false, 'error' => I18n::t('The verification link is invalid or has expired.')];
        }
        $now = Database::nowUtc();
        Database::execute('UPDATE users SET email_verified_at = ?, updated_at = ? WHERE id = ?', [$now, $now, (int) $row['user_id']]);
        Database::execute('UPDATE email_verifications SET used_at = ? WHERE id = ?', [$now, (int) $row['id']]);
        AuditLogger::log((int) $row['user_id'], 'user.email_verified');
        return ['ok' => true];
    }

    public static function emailVerified(int $userId): bool
    {
        return (string) (Database::fetchValue('SELECT email_verified_at FROM users WHERE id = ?', [$userId]) ?? '') !== '';
    }

    /**
     * Buat secret TOTP baru (belum aktif sampai kode dikonfirmasi).
     * @return array{ok: bool, secret?: string, uri?: string, error?: string}
     */
    public static function generateTotpSecret(int $userId): array
    {
        $user = Database::fetchOne('SELECT id, email, totp_enabled FROM users WHERE id = ?', [$userId]);
        if ($user === null) {
            return ['ok' => false, 'error' => I18n::t('User not found.')];
        }
        if ((int) ($user['totp_enabled'] ?? 0) === 1) {
            return ['ok' => false, 'error' => I18n::t('2FA is already enabled. Disable it first to create a new secret.')];
        }
        $secret = TotpService::generateSecret();
        Database::execute('UPDATE users SET totp_secret = ?, totp_enabled = 0, updated_at = ? WHERE id = ?', [TotpService::encryptSecret($secret), Database::nowUtc(), $userId]);
        return [
            'ok' => true,
            'secret' => $secret,
            'uri' => TotpService::otpauthUri($secret, (string) $user['email'], SettingsService::appName()),
        ];
    }

    /** @return array{ok: bool, error?: string} */
    public static function confirmTotp(int $userId, string $code): array
    {
        $stored = Database::fetchValue('SELECT totp_secret FROM users WHERE id = ?', [$userId]);
        $secret = TotpService::decryptSecret($stored !== null ? (string) $stored : null);
        if ($secret === null) {
            return ['ok' => false, 'error' => I18n::t('No 2FA secret has been generated yet.')];
        }
        if (!TotpService::verify($secret, $code)) {
            return ['ok' => false, 'error' => I18n::t('The 2FA code is invalid or has expired.')];
        }
        Database::execute('UPDATE users SET totp_enabled = 1, updated_at = ? WHERE id = ?', [Database::nowUtc(), $userId]);
        AuditLogger::log($userId, 'user.totp_enabled');
        return ['ok' => true];
    }

    /** @return array{ok: bool, error?: string} */
    public static function disableTotp(int $userId, string $code): array
    {
        $row = Database::fetchOne('SELECT totp_secret, totp_enabled FROM users WHERE id = ?', [$userId]);
        if ($row === null || (int) $row['totp_enabled'] !== 1) {
            return ['ok' => false, 'error' => I18n::t('2FA is not enabled yet.')];
        }
        $secret = TotpService::decryptSecret((string) $row['totp_secret']);
        if ($secret === null || !TotpService::verify($secret, $code)) {
            return ['ok' => false, 'error' => I18n::t('The 2FA code is invalid.')];
        }
        Database::execute('UPDATE users SET totp_enabled = 0, totp_secret = NULL, updated_at = ? WHERE id = ?', [Database::nowUtc(), $userId]);
        AuditLogger::log($userId, 'user.totp_disabled');
        return ['ok' => true];
    }

    /** Verifikasi langkah kedua saat login. @return array{ok: bool, error?: string, user_id?: int} */
    public static function completeTotpLogin(string $code): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return ['ok' => false, 'error' => I18n::t('There is no active session.')];
        }
        $userId = (int) ($_SESSION['totp_pending_id'] ?? 0);
        $until = (int) ($_SESSION['totp_pending_until'] ?? 0);
        if ($userId <= 0 || $until < time()) {
            unset($_SESSION['totp_pending_id'], $_SESSION['totp_pending_until']);
            return ['ok' => false, 'error' => I18n::t('The 2FA verification session has expired. Please sign in again.')];
        }
        $stored = Database::fetchValue('SELECT totp_secret FROM users WHERE id = ?', [$userId]);
        $secret = TotpService::decryptSecret($stored !== null ? (string) $stored : null);
        if ($secret === null || !TotpService::verify($secret, $code)) {
            AuditLogger::log($userId, 'user.totp_failed');
            return ['ok' => false, 'error' => I18n::t('The 2FA code is invalid.')];
        }
        unset($_SESSION['totp_pending_id'], $_SESSION['totp_pending_until']);
        $user = Database::fetchOne('SELECT email FROM users WHERE id = ?', [$userId]);
        self::linkPendingTeamInvites($userId, (string) ($user['email'] ?? ''));
        SubscriptionService::ensureUserBilling($userId);
        self::startUserSession($userId);
        AuditLogger::log($userId, 'user.login_totp');
        return ['ok' => true, 'user_id' => $userId];
    }

    public static function hasPendingTotp(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE
            && (int) ($_SESSION['totp_pending_id'] ?? 0) > 0
            && (int) ($_SESSION['totp_pending_until'] ?? 0) >= time();
    }

    /** Cabut semua sesi login (naikkan epoch & bersihkan sesi saat ini). */
    public static function revokeAllSessions(int $userId): int
    {
        Database::execute('UPDATE users SET session_epoch = session_epoch + 1, updated_at = ? WHERE id = ?', [Database::nowUtc(), $userId]);
        $epoch = (int) (Database::fetchValue('SELECT session_epoch FROM users WHERE id = ?', [$userId]) ?? 0);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['session_epoch'] = $epoch;
        }
        AuditLogger::log($userId, 'user.sessions_revoked');
        return $epoch;
    }

    /** Peran efektif pada tenant (owner/admin/viewer). */
    public static function roleOf(int $userId): string
    {
        $membership = Database::fetchOne(
            "SELECT role FROM team_members WHERE member_user_id = ? AND status = 'active' LIMIT 1",
            [$userId]
        );
        return $membership !== null ? (string) $membership['role'] : 'owner';
    }

    private static function startUserSession(int $userId): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
            $_SESSION['user_id'] = $userId;
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
            $_SESSION['session_epoch'] = (int) (Database::fetchValue('SELECT session_epoch FROM users WHERE id = ?', [$userId]) ?? 0);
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
