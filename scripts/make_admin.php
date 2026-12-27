<?php

declare(strict_types=1);

/**
 * From — Grant / revoke superadmin (users.is_admin) for an existing account.
 *
 * Pemakaian:
 *   php scripts/make_admin.php admin@example.com            # jadikan superadmin
 *   php scripts/make_admin.php admin@example.com --revoke   # cabut hak superadmin
 *   php scripts/make_admin.php --list                       # tampilkan daftar superadmin
 *
 * Aman dipakai di produksi: tidak membuat akun atau password baru, hanya
 * mengubah flag is_admin pada akun yang sudah terdaftar, dan menolak mencabut
 * superadmin aktif terakhir.
 */

if (PHP_SAPI !== 'cli' && !defined('FROM_CLI_MODE')) {
    http_response_code(403);
    exit("CLI only.\n");
}
if (!defined('FROM_CLI_MODE')) {
    define('FROM_CLI_MODE', true);
}
putenv('FROM_CLI_MODE=1');
require_once dirname(__DIR__) . '/src/bootstrap.php';

use From\Core\Database;
use From\Services\AdminService;
use From\Services\AuditLogger;

$args = array_slice($argv ?? [], 1);
$revoke = in_array('--revoke', $args, true);
$list = in_array('--list', $args, true);
$email = '';
foreach ($args as $arg) {
    if (!str_starts_with($arg, '-')) {
        $email = strtolower(trim($arg));
        break;
    }
}

if ($list) {
    $admins = Database::fetchAll('SELECT id, email, status, created_at FROM users WHERE is_admin = 1 ORDER BY id ASC');
    if ($admins === []) {
        echo "Belum ada akun superadmin.\n";
        exit(0);
    }
    echo "Akun superadmin (" . count($admins) . "):\n";
    foreach ($admins as $admin) {
        printf("  #%d  %-32s status=%s  dibuat=%s\n", (int) $admin['id'], (string) $admin['email'], (string) $admin['status'], (string) $admin['created_at']);
    }
    exit(0);
}

if ($email === '') {
    echo "Pemakaian:\n";
    echo "  php scripts/make_admin.php <email>            jadikan superadmin\n";
    echo "  php scripts/make_admin.php <email> --revoke   cabut hak superadmin\n";
    echo "  php scripts/make_admin.php --list             daftar superadmin\n";
    exit(1);
}

$user = Database::fetchOne('SELECT id, name, email, status, is_admin FROM users WHERE email = ?', [$email]);
if ($user === null) {
    echo "[GAGAL] Akun dengan email {$email} tidak ditemukan. Daftarkan akun lewat /register terlebih dahulu.\n";
    exit(1);
}

$userId = (int) $user['id'];
$isAdmin = (int) $user['is_admin'] === 1;

if ($revoke) {
    if (!$isAdmin) {
        echo "[INFO] {$email} memang bukan superadmin.\n";
        exit(0);
    }
    if (AdminService::adminCount() <= 1) {
        echo "[GAGAL] Ini superadmin aktif terakhir. Angkat superadmin lain dulu sebelum mencabut.\n";
        exit(1);
    }
    Database::execute('UPDATE users SET is_admin = 0, updated_at = ? WHERE id = ?', [Database::nowUtc(), $userId]);
    AuditLogger::log(null, 'admin.revoked', ['target_user_id' => $userId, 'target_email' => $email, 'via' => 'cli']);
    echo "[OK] Hak superadmin dicabut dari {$email}.\n";
    exit(0);
}

if ($isAdmin) {
    echo "[INFO] {$email} sudah superadmin.\n";
    exit(0);
}
if ((string) $user['status'] !== 'active') {
    echo "[GAGAL] Akun berstatus '{$user['status']}'. Aktifkan dulu sebelum dijadikan superadmin.\n";
    exit(1);
}

Database::execute('UPDATE users SET is_admin = 1, updated_at = ? WHERE id = ?', [Database::nowUtc(), $userId]);
AuditLogger::log(null, 'admin.granted', ['target_user_id' => $userId, 'target_email' => $email, 'via' => 'cli']);
echo "[OK] {$email} sekarang superadmin. Masuk lalu buka /admin.\n";
exit(0);
