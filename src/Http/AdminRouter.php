<?php

declare(strict_types=1);

namespace From\Http;

use From\Core\Security;
use From\Services\AdminService;
use From\Services\AuthService;
use From\Services\SettingsService;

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
        // Panel admin tidak boleh diindeks, di-cache, atau di-embed.
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store, max-age=0');
        header('X-Frame-Options: DENY');

        $user = AuthService::currentUser();
        if ($user === null) {
            header('Location: /login?next=' . rawurlencode($uriPath));
            exit;
        }
        if (!SettingsService::adminIpAllowed(Security::clientIp())) {
            self::renderDenied($user, 403, \t('IP not allowed'), \t(
                'The IP address :ip is not on the admin panel allowlist.',
                ['ip' => Security::maskIp(Security::clientIp())]
            ));
            return;
        }
        if (!AuthService::isAdmin($user)) {
            self::renderDenied($user, 403, \t('Access denied'), \t('This account does not have superadmin rights.'));
            return;
        }

        $path = trim(substr($uriPath, strlen('/admin')), '/');
        $segments = $path === '' ? [] : array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== ''));
        $section = $segments[0] ?? 'overview';
        $id = isset($segments[1]) ? (int) $segments[1] : 0;
        $action = $segments[2] ?? '';

        try {
            if ($method === 'POST') {
                self::handlePost($user, $segments);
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
                    'q' => (string) ($_GET['q'] ?? ''),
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

            case 'settings':
                self::renderPage('admin/settings.php', [
                    'user' => $user,
                    'activeNav' => 'settings',
                    'pageTitle' => 'Konfigurasi Aplikasi',
                    'groups' => SettingsService::grouped(),
                    'values' => SettingsService::all(false),
                    'savedSecrets' => SettingsService::savedSecrets(),
                    'flash' => self::takeFlash(),
                ]);
                return;

            case 'ops':
                self::renderPage('admin/ops.php', [
                    'user' => $user,
                    'activeNav' => 'ops',
                    'pageTitle' => 'Operasional & Kesehatan',
                    'health' => \From\Services\OpsService::health(),
                    'cronState' => \From\Services\OpsService::cronState(),
                    'backups' => \From\Services\OpsService::backups(8),
                    'mailStats' => \From\Services\MailService::stats(),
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
     * @param list<string> $segments
     */
    private static function handlePost(array $user, array $segments): void
    {
        $adminId = (int) $user['id'];
        $section = $segments[0] ?? '';
        $id = (int) ($segments[1] ?? 0);
        $action = $segments[2] ?? '';
        $back = '/admin/' . $section . ($id > 0 ? '/' . $id : '');

        if (!Security::verifyCsrf((string) ($_POST['_csrf'] ?? ''))) {
            self::flash('error', 'Token CSRF tidak valid atau kedaluwarsa. Muat ulang halaman lalu coba lagi.');
            self::redirect('/admin/' . $section);
        }

        // Konfigurasi aplikasi (branding, pembayaran, analitik, notifikasi, keamanan)
        if ($section === 'settings') {
            $result = SettingsService::save($_POST, $adminId);
            if (!$result['ok']) {
                self::flash('error', implode(' ', $result['errors']));
            } elseif ($result['changed'] === []) {
                self::flash('ok', 'Tidak ada perubahan yang perlu disimpan.');
            } else {
                self::flash('ok', count($result['changed']) . ' pengaturan disimpan.');
            }
            self::redirect('/admin/settings');
        }

        // Pembayaran: pencatatan manual & verifikasi
        if ($section === 'payments') {
            $second = $segments[1] ?? '';
            if ($second === 'create') {
                $result = AdminService::createPayment($adminId, $_POST);
                self::flash(
                    $result['ok'] ? 'ok' : 'error',
                    $result['ok']
                        ? 'Pembayaran ' . (string) ($result['payment']['reference_id'] ?? '') . ' berhasil dicatat.'
                        : (string) ($result['error'] ?? 'Gagal mencatat pembayaran.')
                );
                self::redirect('/admin/payments');
            }
            $paymentId = (int) $second;
            if ($paymentId > 0 && in_array($action, ['paid', 'pending', 'failed'], true)) {
                $result = AdminService::setPaymentStatus($adminId, $paymentId, $action);
                self::flash(
                    $result['ok'] ? 'ok' : 'error',
                    $result['ok'] ? 'Status pembayaran diperbarui menjadi ' . $action . '.' : (string) ($result['error'] ?? 'Gagal memperbarui pembayaran.')
                );
                self::redirect('/admin/payments');
            }
            self::flash('error', 'Aksi pembayaran tidak dikenal.');
            self::redirect('/admin/payments');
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

            case 'ops/purge':
                $result = \From\Services\OpsService::purgeOldData();
                \From\Services\AuditLogger::log($adminId, 'admin.retention_purged', $result);
                self::flash('ok', 'Retensi dijalankan: ' . $result['raw_events'] . ' raw event & ' . $result['web_vitals'] . ' sampel vitals dihapus.');
                self::redirect('/admin/ops');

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
    /**
     * Halaman 403 mandiri (tanpa layout & navigasi admin).
     *
     * @param array<string, mixed> $user
     */
    private static function renderDenied(array $user, int $status, string $pageTitle, string $message): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        $csrfToken = Security::csrfToken();
        $appUrl = rtrim((string) \From\Core\Config::get('app.url', ''), '/');
        extract(compact('user', 'pageTitle', 'message', 'csrfToken', 'appUrl'), EXTR_SKIP);
        require dirname(__DIR__) . '/Views/admin/denied.php';
        exit;
    }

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
