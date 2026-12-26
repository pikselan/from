<?php

declare(strict_types=1);

namespace From\Http;

use From\Core\Security;
use From\Services\AdminService;
use From\Services\AuthService;

/**
 * AdminRouter — server-rendered superadmin back-office (/admin/*).
 *
 * Semua rute di bawah ini mewajibkan sesi login dengan users.is_admin = 1.
 * Mutasi memakai pola POST → redirect → GET dengan CSRF wajib, dan setiap aksi
 * menulis jejak audit melalui AdminService.
 */
final class AdminRouter
{
    private const FLASH_KEY = 'admin_flash';

    public static function handle(string $uriPath, string $method): void
    {
        $user = AuthService::currentUser();
        if ($user === null) {
            header('Location: /login?next=' . rawurlencode($uriPath));
            exit;
        }
        if (!AuthService::isAdmin($user)) {
            self::renderPage('admin/forbidden.php', [
                'user' => $user,
                'activeNav' => '',
                'pageTitle' => 'Akses Ditolak',
            ], 403);
            return;
        }

        $path = trim(substr($uriPath, strlen('/admin')), '/');
        $segments = $path === '' ? [] : array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== ''));
        $section = $segments[0] ?? 'overview';
        $id = isset($segments[1]) ? (int) $segments[1] : 0;
        $action = $segments[2] ?? '';

        try {
            if ($method === 'POST') {
                self::handlePost($user, $section, $id, $action);
                return;
            }
            self::handleGet($user, $section, $id);
        } catch (\Throwable $e) {
            \From\Core\Logger::error('admin', 'admin route failed', [
                'error' => $e->getMessage(),
                'path' => $uriPath,
                'exception' => get_class($e),
            ]);
            self::renderPage('admin/error.php', [
                'user' => $user,
                'activeNav' => '',
                'pageTitle' => 'Terjadi Kesalahan',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function handleGet(array $user, string $section, int $id): void
    {
        switch ($section) {
            case 'users':
                if ($id > 0) {
                    $detail = AdminService::getUser($id);
                    if ($detail === null) {
                        self::renderPage('admin/error.php', [
                            'user' => $user,
                            'activeNav' => 'users',
                            'pageTitle' => 'Akun Tidak Ditemukan',
                            'message' => 'Tenant dengan ID ' . $id . ' tidak ada.',
                        ], 404);
                        return;
                    }
                    self::renderPage('admin/user_detail.php', [
                        'user' => $user,
                        'activeNav' => 'users',
                        'pageTitle' => 'Tenant #' . $id,
                        'detail' => $detail,
                        'flash' => self::takeFlash(),
                    ]);
                    return;
                }
                $filters = [
                    'q' => (string) ($_GET['q'] ?? ''),
                    'plan' => (string) ($_GET['plan'] ?? ''),
                    'status' => (string) ($_GET['status'] ?? ''),
                    'page' => (int) ($_GET['page'] ?? 1),
                ];
                self::renderPage('admin/users.php', [
                    'user' => $user,
                    'activeNav' => 'users',
                    'pageTitle' => 'Pengguna & Tenant',
                    'filters' => $filters,
                    'result' => AdminService::listUsers($filters),
                    'flash' => self::takeFlash(),
                ]);
                return;

            case 'sites':
                $filters = [
                    'q' => (string) ($_GET['q'] ?? ''),
                    'status' => (string) ($_GET['status'] ?? ''),
                    'page' => (int) ($_GET['page'] ?? 1),
                ];
                self::renderPage('admin/sites.php', [
                    'user' => $user,
                    'activeNav' => 'sites',
                    'pageTitle' => 'Domain Terdaftar',
                    'filters' => $filters,
                    'result' => AdminService::listSites($filters),
                    'flash' => self::takeFlash(),
                ]);
                return;

            case 'payments':
                $filters = [
                    'status' => (string) ($_GET['status'] ?? ''),
                    'page' => (int) ($_GET['page'] ?? 1),
                ];
                self::renderPage('admin/payments.php', [
                    'user' => $user,
                    'activeNav' => 'payments',
                    'pageTitle' => 'Pembayaran',
                    'filters' => $filters,
                    'result' => AdminService::listPayments($filters),
                    'flash' => self::takeFlash(),
                ]);
                return;

            case 'audit':
                $filters = [
                    'q' => (string) ($_GET['q'] ?? ''),
                    'page' => (int) ($_GET['page'] ?? 1),
                ];
                self::renderPage('admin/audit.php', [
                    'user' => $user,
                    'activeNav' => 'audit',
                    'pageTitle' => 'Audit Log',
                    'filters' => $filters,
                    'result' => AdminService::listAudit($filters),
                    'flash' => self::takeFlash(),
                ]);
                return;

            case 'overview':
            default:
                self::renderPage('admin/overview.php', [
                    'user' => $user,
                    'activeNav' => 'overview',
                    'pageTitle' => 'Ringkasan Platform',
                    'stats' => AdminService::overview(),
                    'flash' => self::takeFlash(),
                ]);
                return;
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function handlePost(array $user, string $section, int $id, string $action): void
    {
        $adminId = (int) $user['id'];
        $back = '/admin/' . $section . ($id > 0 ? '/' . $id : '');

        if (!Security::verifyCsrf((string) ($_POST['_csrf'] ?? ''))) {
            self::flash('error', 'Token CSRF tidak valid atau kedaluwarsa. Muat ulang halaman lalu coba lagi.');
            self::redirect($back);
        }
        if ($id <= 0) {
            self::flash('error', 'Aksi tidak valid: ID tidak ditemukan.');
            self::redirect('/admin/' . $section);
        }

        $result = ['ok' => false, 'error' => 'Aksi tidak dikenal.'];

        switch ($section . '/' . $action) {
            case 'users/status':
                $result = AdminService::setUserStatus($adminId, $id, (string) ($_POST['status'] ?? ''));
                break;

            case 'users/plan':
                $result = AdminService::setUserPlan($adminId, $id, (string) ($_POST['plan'] ?? ''));
                break;

            case 'users/admin':
                $grant = (string) ($_POST['grant'] ?? '') === '1';
                $result = AdminService::setUserAdmin($adminId, $id, $grant);
                break;

            case 'sites/lock':
                $result = AdminService::setSiteLock($adminId, $id, true, (string) ($_POST['reason'] ?? ''));
                if ($result['ok']) {
                    self::flash('ok', 'Domain #' . $id . ' dikunci. Collector akan menolak event baru (403).');
                }
                break;

            case 'sites/unlock':
                $result = AdminService::setSiteLock($adminId, $id, false);
                if ($result['ok']) {
                    self::flash('ok', 'Domain #' . $id . ' dibuka kembali dan aktif.');
                }
                break;
        }

        if (!$result['ok']) {
            self::flash('error', $result['error'] ?? 'Aksi gagal.');
        } elseif (!isset($_SESSION[self::FLASH_KEY])) {
            self::flash('ok', 'Perubahan tersimpan.');
        }

        self::redirect($back);
    }

    /**
     * @param array<string, mixed> $vars
     */
    private static function renderPage(string $template, array $vars, int $status = 200): void
    {
        http_response_code($status);
        $vars['csrfToken'] = Security::csrfToken();
        $vars['appUrl'] = rtrim((string) \From\Core\Config::get('app.url', ''), '/');

        ob_start();
        extract($vars, EXTR_SKIP);
        require dirname(__DIR__) . '/Views/' . $template;
        $pageContent = (string) ob_get_clean();

        extract($vars, EXTR_SKIP);
        require dirname(__DIR__) . '/Views/admin/layout.php';
        exit;
    }

    private static function flash(string $type, string $message): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::FLASH_KEY] = ['type' => $type, 'message' => $message];
        }
    }

    /**
     * @return array{type: string, message: string}|null
     */
    private static function takeFlash(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION[self::FLASH_KEY])) {
            return null;
        }
        $flash = $_SESSION[self::FLASH_KEY];
        unset($_SESSION[self::FLASH_KEY]);
        return is_array($flash) ? ['type' => (string) ($flash['type'] ?? 'ok'), 'message' => (string) ($flash['message'] ?? '')] : null;
    }

    private static function redirect(string $to): never
    {
        header('Location: ' . $to, true, 302);
        exit;
    }
}
