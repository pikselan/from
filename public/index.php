<?php

declare(strict_types=1);

/**
 * From — Front Controller & Clean Web Router
 * Works under Apache/Nginx DocumentRoot=public/, php -S -t public public/index.php,
 * or shared-hosting root fallback.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use From\Core\Config;
use From\Core\Logger;
use From\Core\Response;
use From\Core\Security;
use From\Http\AdminRouter;
use From\Services\AuthService;
use From\Services\SiteService;

Response::htmlSecurityHeaders();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uriPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$uriPath = is_string($uriPath) && $uriPath !== '' ? rtrim($uriPath, '/') : '/';
if ($uriPath === '') {
    $uriPath = '/';
}
$routeParam = (string) ($_GET['route'] ?? '');

// Helper to render standalone view
$renderView = static function (string $__template, array $__vars = []): void {
    extract($__vars, EXTR_SKIP);
    require dirname(__DIR__) . '/src/Views/' . $__template;
};

// ----------------------------------------------------------------------------
// Route: /t.js (Lightweight Tracking Snippet served directly at root)
// ----------------------------------------------------------------------------
if ($uriPath === '/t.js') {
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    readfile(__DIR__ . '/t.js');
    exit;
}

// ----------------------------------------------------------------------------
// Route: /api/{endpoint}.php front-controller fallback (for single-router servers)
// ----------------------------------------------------------------------------
if (str_starts_with($uriPath, '/api/') && str_ends_with($uriPath, '.php')) {
    $apiName = basename($uriPath);
    $allowedApis = [
        'sites.php', 'notifications.php', 'collect.php', 'stats.php',
        'export.php', 'billing.php', 'audits.php', 'audit-run.php',
        'uptime.php', 'billing-webhook.php', 'settings.php',
    ];
    if (in_array($apiName, $allowedApis, true) && is_file(__DIR__ . '/api/' . $apiName)) {
        require __DIR__ . '/api/' . $apiName;
        exit;
    }
}

// ----------------------------------------------------------------------------
// Route: /login
// ----------------------------------------------------------------------------
if ($uriPath === '/login' || $routeParam === 'login') {
    $notice = isset($_GET['reset']) && $_GET['reset'] === 'ok' ? 'Password berhasil diperbarui. Silakan masuk dengan password baru.' : null;
    $error = null;
    $email = '';

    if ($method === 'GET' && isset($_GET['demo']) && $_GET['demo'] === '1') {
        try {
            AuthService::loginDemo();
            header('Location: /app');
            exit;
        } catch (\Throwable $e) {
            $error = 'Akun demo belum siap. Jalankan php scripts/seed.php terlebih dahulu.';
        }
    }

    if ($method === 'POST') {
        $email = (string) ($_POST['email'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        if (!Security::verifyCsrf((string) ($_POST['_csrf'] ?? ''))) {
            $error = 'Token CSRF tidak valid. Silakan muat ulang halaman.';
        } else {
            $res = AuthService::login($email, $password);
            if ($res['ok']) {
                $nextTarget = (string) ($_GET['next'] ?? '');
                $redirectTo = '/app';
                if ($nextTarget !== '' && str_starts_with($nextTarget, '/admin') && AuthService::isAdmin()) {
                    $redirectTo = $nextTarget;
                }
                header('Location: ' . $redirectTo);
                exit;
            }
            $error = $res['error'] ?? 'Gagal masuk.';
        }
    }

    if (AuthService::currentUser() !== null && $method === 'GET' && !isset($_GET['demo'])) {
        header('Location: /app');
        exit;
    }

    $renderView('auth/login.php', ['error' => $error, 'notice' => $notice, 'email' => $email]);
    exit;
}

// ----------------------------------------------------------------------------
// Route: /register
// ----------------------------------------------------------------------------
if ($uriPath === '/register' || $routeParam === 'register') {
    $error = null;
    $name = '';
    $email = '';
    $plan = (string) ($_GET['plan'] ?? 'free');

    if ($method === 'POST') {
        $name = (string) ($_POST['name'] ?? '');
        $email = (string) ($_POST['email'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        $plan = (string) ($_POST['plan'] ?? 'free');
        if (!Security::verifyCsrf((string) ($_POST['_csrf'] ?? ''))) {
            $error = 'Token CSRF tidak valid. Silakan muat ulang halaman.';
        } else {
            $res = AuthService::register($name, $email, $password, $plan);
            if ($res['ok']) {
                header('Location: /app/sites?welcome=1');
                exit;
            }
            $error = $res['error'] ?? 'Pendaftaran gagal.';
        }
    }

    $renderView('auth/register.php', ['error' => $error, 'name' => $name, 'email' => $email, 'plan' => $plan]);
    exit;
}

// ----------------------------------------------------------------------------
// Route: /logout
// ----------------------------------------------------------------------------
if ($uriPath === '/logout' || $routeParam === 'logout') {
    if ($method === 'POST' || $method === 'GET') {
        AuthService::logout();
    }
    header('Location: /');
    exit;
}

// ----------------------------------------------------------------------------
// Route: /forgot-password & /reset-password
// ----------------------------------------------------------------------------
if ($uriPath === '/forgot-password' || $routeParam === 'forgot-password') {
    $error = null;
    $notice = null;
    $devResetUrl = null;
    $email = '';

    if ($method === 'POST') {
        $email = (string) ($_POST['email'] ?? '');
        if (!Security::verifyCsrf((string) ($_POST['_csrf'] ?? ''))) {
            $error = 'Token CSRF tidak valid.';
        } else {
            $res = AuthService::requestPasswordReset($email, (string) Config::get('app.url'));
            if ($res['ok']) {
                $notice = $res['message'];
                $devResetUrl = $res['dev_reset_url'] ?? null;
            } else {
                $error = $res['message'];
            }
        }
    }

    $renderView('auth/forgot.php', [
        'error' => $error,
        'notice' => $notice,
        'devResetUrl' => $devResetUrl,
        'email' => $email,
    ]);
    exit;
}

if ($uriPath === '/reset-password' || $routeParam === 'reset-password') {
    $token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
    $error = null;

    if ($method === 'POST') {
        $pw = (string) ($_POST['password'] ?? '');
        $pw2 = (string) ($_POST['password_confirm'] ?? '');
        if (!Security::verifyCsrf((string) ($_POST['_csrf'] ?? ''))) {
            $error = 'Token CSRF tidak valid.';
        } elseif ($pw !== $pw2) {
            $error = 'Konfirmasi password tidak cocok.';
        } else {
            $res = AuthService::resetPassword($token, $pw);
            if ($res['ok']) {
                header('Location: /login?reset=ok');
                exit;
            }
            $error = $res['error'] ?? 'Reset password gagal.';
        }
    }

    $renderView('auth/reset.php', ['token' => $token, 'error' => $error]);
    exit;
}

// ----------------------------------------------------------------------------
// Route: /share/{token} (Public Read-Only Share Link with Watermark)
// ----------------------------------------------------------------------------
if (str_starts_with($uriPath, '/share/') || $routeParam === 'share') {
    $token = $routeParam === 'share' ? (string) ($_GET['token'] ?? '') : substr($uriPath, 7);
    $token = trim(explode('/', $token, 2)[0]);
    $share = SiteService::getShareByToken($token);
    if ($share === null) {
        http_response_code(404);
        echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>Share Link Tidak Ditemukan — From</title><link rel="stylesheet" href="/assets/css/app.css"></head><body class="min-h-full flex items-center justify-center p-6"><div class="from-card max-w-md p-8 text-center space-y-3"><h1 class="text-xl font-bold">Tautan Share Tidak Ditemukan</h1><p class="text-sm text-slate-500">Tautan read-only ini sudah dinonaktifkan atau paket pemilik tidak mengaktifkan fitur share link.</p><a href="/" class="from-btn-primary">Ke Beranda From</a></div></body></html>';
        exit;
    }
    $renderView('share.php', [
        'share' => $share,
        'site' => $share['site'],
        'plan' => $share['plan'],
    ]);
    exit;
}

// ----------------------------------------------------------------------------
// Route: /app & /app/{section} (Authenticated Multi-Tenant Dashboard)
// ----------------------------------------------------------------------------
if ($uriPath === '/app' || str_starts_with($uriPath, '/app/') || $routeParam === 'app') {
    $user = AuthService::currentUser();
    if ($user === null) {
        header('Location: /login');
        exit;
    }

    $section = 'analytics';
    if ($routeParam === 'app' && isset($_GET['section']) && $_GET['section'] !== '') {
        $section = (string) $_GET['section'];
    } elseif (str_starts_with($uriPath, '/app/')) {
        $section = trim(substr($uriPath, 5), '/');
        if ($section === '') {
            $section = 'analytics';
        }
    }

    $ownerId = (int) $user['tenant_owner_id'];
    $sites = SiteService::listSites($ownerId);
    $requestedSiteId = (int) ($_GET['site_id'] ?? $_COOKIE['from_active_site'] ?? 0);
    $activeSite = null;
    foreach ($sites as $s) {
        if ((int) $s['id'] === $requestedSiteId) {
            $activeSite = $s;
            break;
        }
    }
    if ($activeSite === null && $sites !== []) {
        foreach ($sites as $s) {
            if (!empty($s['is_active']) && empty($s['is_locked'])) {
                $activeSite = $s;
                break;
            }
        }
        if ($activeSite === null) {
            $activeSite = $sites[0];
        }
    }

    $plan = $user['billing']['plan'];
    $subscription = $user['billing']['subscription'];
    $usage = $user['billing']['usage'];
    $appUrl = \From\Services\SettingsService::appUrl();
    $paymentSettings = \From\Services\SettingsService::payment();

    // ------------------------------------------------------------------------
    // Ekspor laporan bulanan (SVG untuk diunduh / dirasterisasi menjadi JPG).
    // ------------------------------------------------------------------------
    if ($section === 'reports/export') {
        $exportYear = max(2000, min(2100, (int) ($_GET['year'] ?? gmdate('Y'))));
        $exportMonth = (int) ($_GET['month'] ?? gmdate('n'));
        if ($exportMonth < 1 || $exportMonth > 12) {
            $exportMonth = (int) gmdate('n');
        }
        if ($activeSite === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Belum ada domain aktif untuk diekspor.';
            exit;
        }
        $exportReport = \From\Services\ReportService::build(
            (int) $activeSite['id'],
            $exportYear,
            $exportMonth,
            (string) ($plan['code'] ?? 'free')
        );
        $exportSvg = \From\Services\ReportExportService::visual($exportReport, $activeSite);
        $exportSlug = trim((string) preg_replace('/[^a-z0-9.]+/', '-', strtolower((string) $activeSite['domain'])), '-') ?: 'situs';
        $exportName = 'laporan-' . $exportSlug . '-' . $exportYear . '-' . sprintf('%02d', $exportMonth) . '.svg';
        \From\Services\ReportExportService::emit($exportSvg, $exportName, isset($_GET['dl']));
        exit;
    }

    // Render active dashboard section inside layout
    ob_start();
    $pageTitle = 'Dashboard';
    $activeNav = $section;

    switch ($section) {
        case 'sites':
            $pageTitle = 'Domains & Snippet';
            $openNew = isset($_GET['new']) || isset($_GET['welcome']);
            $renderView('dashboard/sites.php', [
                'user' => $user,
                'sites' => $sites,
                'activeSite' => $activeSite,
                'plan' => $plan,
                'subscription' => $subscription,
                'appUrl' => $appUrl,
                'openNew' => $openNew,
            ]);
            break;

        case 'seo':
            $pageTitle = 'SEO Diagnostic Lite';
            $renderView('dashboard/seo.php', ['user' => $user, 'sites' => $sites, 'activeSite' => $activeSite, 'plan' => $plan]);
            break;

        case 'security':
            $pageTitle = 'Security Header & TLS Hygiene';
            $renderView('dashboard/security.php', ['user' => $user, 'sites' => $sites, 'activeSite' => $activeSite, 'plan' => $plan]);
            break;

        case 'uptime':
            $pageTitle = 'Uptime & Latency Monitor';
            $renderView('dashboard/uptime.php', ['user' => $user, 'sites' => $sites, 'activeSite' => $activeSite, 'plan' => $plan]);
            break;

        case 'reports':
            $pageTitle = 'Laporan Lengkap';
            $reportYear = (int) ($_GET['year'] ?? gmdate('Y'));
            $reportMonth = (int) ($_GET['month'] ?? gmdate('n'));
            if ($reportMonth < 1 || $reportMonth > 12) {
                $reportMonth = (int) gmdate('n');
            }
            $reportSiteId = $activeSite !== null ? (int) $activeSite['id'] : 0;
            $renderView('dashboard/reports.php', [
                'user' => $user,
                'sites' => $sites,
                'activeSite' => $activeSite,
                'plan' => $plan,
                'report' => \From\Services\ReportService::build($reportSiteId, $reportYear, $reportMonth, (string) ($plan['code'] ?? 'free')),
                'reportYears' => \From\Services\ReportService::availableYears($reportSiteId),
            ]);
            break;

        case 'billing':
            $pageTitle = 'Billing, Kuota & Paket';
            $renderView('dashboard/billing.php', [
                'user' => $user,
                'sites' => $sites,
                'plan' => $plan,
                'subscription' => $subscription,
                'usage' => $usage,
                'paymentSettings' => $paymentSettings,
            ]);
            break;

        case 'settings':
            $pageTitle = 'Pengaturan, Keamanan & Tim';
            $renderView('dashboard/settings.php', ['user' => $user, 'plan' => $plan, 'sites' => $sites]);
            break;

        case 'analytics':
        default:
            $pageTitle = 'Analitik Pengunjung';
            $activeNav = 'analytics';
            $renderView('dashboard/analytics.php', [
                'user' => $user,
                'sites' => $sites,
                'activeSite' => $activeSite,
                'plan' => $plan,
                'subscription' => $subscription,
                'usage' => $usage,
                'appUrl' => $appUrl,
            ]);
            break;
    }

    $pageContent = (string) ob_get_clean();
    $renderView('layout.php', [
        'user' => $user,
        'sites' => $sites,
        'activeSite' => $activeSite,
        'activeNav' => $activeNav,
        'pageTitle' => $pageTitle,
        'pageContent' => $pageContent,
    ]);
    exit;
}

// ----------------------------------------------------------------------------
// Route: /admin & /admin/{section} (Superadmin back-office — users.is_admin = 1)
// ----------------------------------------------------------------------------
if ($uriPath === '/admin' || str_starts_with($uriPath, '/admin/')) {
    AdminRouter::handle($uriPath, $method);
    exit;
}

// ----------------------------------------------------------------------------
// Route: /demo (Interactive live snippet test page — built in Fase 2)
// ----------------------------------------------------------------------------
if ($uriPath === '/demo' || $routeParam === 'demo') {
    $demoView = dirname(__DIR__) . '/src/Views/demo.php';
    if (is_file($demoView)) {
        $user = AuthService::currentUser();
        $siteKey = '';
        $domainLabel = 'Preview Demo';
        $reqSiteId = (int) ($_GET['site_id'] ?? 0);
        if ($reqSiteId > 0) {
            $row = \From\Core\Database::fetchOne('SELECT site_key, domain FROM sites WHERE id = ?', [$reqSiteId]);
            if ($row !== null) {
                $siteKey = (string) $row['site_key'];
                $domainLabel = (string) $row['domain'];
            }
        } elseif ($user !== null) {
            $sites = SiteService::listSites((int) $user['tenant_owner_id']);
            if ($sites !== []) {
                $siteKey = (string) $sites[0]['site_key'];
                $domainLabel = (string) $sites[0]['domain'];
            }
        } else {
            $row = \From\Core\Database::fetchOne('SELECT site_key, domain FROM sites WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
            if ($row !== null) {
                $siteKey = (string) $row['site_key'];
                $domainLabel = (string) $row['domain'];
            }
        }
        $renderView('demo.php', [
            'siteKey' => $siteKey,
            'domainLabel' => $domainLabel,
            'appUrl' => rtrim((string) Config::get('app.url'), '/'),
        ]);
        exit;
    }
}

// ----------------------------------------------------------------------------
// Route: / (Landing Page for guests, or direct /app redirect? Let's show Landing with direct Dashboard CTA)
// ----------------------------------------------------------------------------
$currentUser = AuthService::currentUser();
$renderView('landing.php', ['currentUser' => $currentUser]);
