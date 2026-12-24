<?php
declare(strict_types=1);

namespace From;

/** DB-backed PHP session: hemat inode di cPanel, tidak bergantung session.save_path. */
final class Session implements \SessionHandlerInterface
{
    private function key(string $id): string
    {
        return hash('sha256', $id);
    }

    public function open($savePath, $sessionName): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read($id): string
    {
        $row = Database::one('SELECT payload_json FROM sessions WHERE id = ? AND expires_at > ?', [
            $this->key($id), Database::now(),
        ]);
        return $row ? (string) ($row['payload_json'] ?? '') : '';
    }

    public function write($id, $data): bool
    {
        $days = max(1, (int) from_config()['session_days']);
        $exp = gmdate('Y-m-d H:i:s', time() + $days * 86400);
        Database::q(
            'INSERT INTO sessions (id, user_id, csrf_token, payload_json, expires_at)
             VALUES (?, 0, ?, ?, ?)
             ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), expires_at = VALUES(expires_at)',
            [$this->key($id), '', (string) $data, $exp]
        );
        return true;
    }

    public function destroy($id): bool
    {
        Database::q('DELETE FROM sessions WHERE id = ?', [$this->key($id)]);
        return true;
    }

    public function gc($max_lifetime): bool
    {
        Database::q('DELETE FROM sessions WHERE expires_at < ?', [Database::now()]);
        return true;
    }

    public function create_sid(): string
    {
        return Security::randomToken(32);
    }

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name('from_session');
        session_set_save_handler(new self(), true);
        session_start();
    }

    public static function bindUser(int $userId): void
    {
        $exp = gmdate('Y-m-d H:i:s', time() + max(1, (int) from_config()['session_days']) * 86400);
        Database::q(
            'INSERT INTO sessions (id, user_id, csrf_token, payload_json, expires_at)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), csrf_token = VALUES(csrf_token), expires_at = VALUES(expires_at)',
            [
                hash('sha256', session_id()),
                $userId,
                $_SESSION['csrf_token'] ?? '',
                session_encode() ?: '',
                $exp,
            ]
        );
    }

    public static function regenerate(): void
    {
        $old = hash('sha256', session_id());
        session_regenerate_id(true);
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        Database::q('UPDATE sessions SET id = ?, user_id = ? WHERE id = ?', [
            hash('sha256', session_id()), $uid, $old,
        ]);
        Security::csrfToken();
    }
}
