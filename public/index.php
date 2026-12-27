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
use From\Core\I18n;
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
// Route: /robots.txt (area privat tidak boleh dirayapi mesin pencari)
// ----------------------------------------------------------------------------
if ($uriPath === '/robots.txt') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo "User-agent: *\n"
        . "Allow: /$\n"
        . "Disallow: /app\n"
        . "Disallow: /admin\n"
        . "Disallow: /api/\n"
        . "Disallow: /login\n"
        . "Disallow: /register\n"
        . "Disallow: /reset-password\n"
        . "Disallow: /share/\n";
    exit;
}

// ----------------------------------------------------------------------------
// Route: /healthz (health check tanpa autentikasi, dipakai monitoring eksternal)
// ----------------------------------------------------------------------------
if ($uriPath === '/healthz' || $routeParam === 'healthz') {
    $health = \From\Services\OpsService::health();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    http_response_code($health['ok'] ? 200 : 503);
    echo json_encode($health, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ----------------------------------------------------------------------------
// Route: /verify-email (konfirmasi alamat email dari tautan MailService)
// ----------------------------------------------------------------------------
if ($uriPath === '/verify-email' || $routeParam === 'verify-email') {
    $token = (string) ($_GET['token'] ?? '');
    $res = AuthService::verifyEmail($token);
    $_SESSION['flash_verify'] = $res['ok']
        ? 'Email berhasil diverifikasi. Silakan masuk.'
        : (string) ($res['error'] ?? 'Tautan verifikasi tidak valid.');
    header('Location: /login?verified=' . ($res['ok'] ? '1' : '0'));
    exit;
}

// ----------------------------------------------------------------------------
// Route: /login/totp (langkah kedua login bila 2FA aktif)
// ----------------------------------------------------------------------------
if ($uriPath === '/login/totp' || $routeParam === 'login/totp') {
    if (!AuthService::hasPendingTotp()) {
        header('Location: /login');
        exit;
    }
    $totpError = null;
    if ($method === 'POST') {
        if (!Security::verifyCsrf((string) ($_POST['_csrf'] ?? ''))) {
            $totpError = 'Token CSRF tidak valid. Silakan muat ulang halaman.';
        } else {
            $res = AuthService::completeTotpLogin((string) ($_POST['code'] ?? ''));
            if ($res['ok']) {
                header('Location: /app');
                exit;
            }
            $totpError = (string) ($res['error'] ?? 'Kode 2FA tidak valid.');
        }
    }
    $renderView('auth/totp.php', ['error' => $totpError]);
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
        'uptime.php', 'billing-webhook.php', 'settings.php', 'v1-stats.php',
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
    $notice = isset($_GET['reset']) && $_GET['reset'] === 'ok' ? t('Your password was updated. Please sign in with the new password.') : null;
    $error = null;
    $email = '';

    if ($method === 'GET' && isset($_GET['demo']) && $_GET['demo'] === '1') {
        try {
            AuthService::loginDemo();
            header('Location: /app');
            exit;
        } catch (\Throwable $e) {
            $error = t('The demo account is not ready. Run php scripts/seed.php first.');
        }
    }

    if ($method === 'POST') {
        $email = (string) ($_POST['email'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        if (!Security::verifyCsrf((string) ($_POST['_csrf'] ?? ''))) {
            $error = t('Invalid CSRF token. Please reload the page.');
        } else {
            $res = AuthService::login($email, $password);
            if ($res['ok'] && !empty($res['totp_required'])) {
                header('Location: /login/totp');
                exit;
            }
            if ($res['ok']) {
                $nextTarget = (string) ($_GET['next'] ?? '');
                $redirectTo = '/app';
                if ($nextTarget !== '' && str_starts_with($nextTarget, '/admin') && AuthService::isAdmin()) {
                    $redirectTo = $nextTarget;
                }
                header('Location: ' . $redirectTo);
                exit;
            }
            $error = $res['error'] ?? t('Sign-in failed.');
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
            $error = t('Invalid CSRF token. Please reload the page.');
        } else {
            $res = AuthService::register($name, $email, $password, $plan);
            if ($res['ok']) {
                header('Location: ' . (!empty($res['verify_required']) ? '/login?verify=sent' : '/app/sites?welcome=1'));
                exit;
            }
            $error = $res['error'] ?? t('Registration failed.');
        }
    }

    $renderView('auth/register.php', [
        'error' => $error,
        'name' => $name,
        'email' => $email,
        'plan' => $plan,
        'trialEnabled' => (string) \From\Services\SettingsService::get('billing.trial_enabled', '1') === '1',
        'trialDays' => \From\Services\SubscriptionService::trialDays(),
    ]);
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
            $error = t('Invalid CSRF token.');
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
            $error = t('Invalid CSRF token.');
        } elseif ($pw !== $pw2) {
            $error = t('The password confirmation does not match.');
        } else {
            $res = AuthService::resetPassword($token, $pw);
            if ($res['ok']) {
                header('Location: /login?reset=ok');
                exit;
            }
            $error = $res['error'] ?? t('Password reset failed.');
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
        echo '<!DOCTYPE html><html lang="' . \From\Core\I18n::htmlLang() . '"><head><meta charset="utf-8"><title>' . \From\Core\Security::e(t('Share link not found')) . ' — From</title><link rel="stylesheet" href="/assets/css/app.css"></head><body class="min-h-full flex items-center justify-center p-6"><div class="from-card max-w-md p-8 text-center space-y-3"><h1 class="text-xl font-bold">' . \From\Core\Security::e(t('Share link not found')) . '</h1><p class="text-sm text-slate-500">' . \From\Core\Security::e(t('This read-only link has been disabled, or the owner plan does not include share links.')) . '</p><a href="/" class="from-btn-primary">' . \From\Core\Security::e(t('Back to From home')) . '</a></div></body></html>';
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
    // Aksi POST tenant: pengaturan keamanan/2FA, growth (anotasi/goal/alert),
    // dan operasi billing (invoice). Semua mutasi wajib CSRF + peran owner/admin.
    // ------------------------------------------------------------------------
    if ($method === 'POST' && in_array($section, ['settings', 'growth'], true)) {
        $role = (string) ($user['team_role'] ?? 'owner');
        if (!in_array($role, ['owner', 'admin'], true)) {
            header('Location: /app/' . $section . '?err=forbidden');
            exit;
        }
        if (!Security::verifyCsrf((string) ($_POST['_csrf'] ?? ''))) {
            header('Location: /app/' . $section . '?err=csrf');
            exit;
        }
        $action = (string) ($_POST['action'] ?? '');
        $notice = 'ok';
        switch ($action) {
            case 'request_verification':
                $res = \From\Services\AuthService::requestEmailVerification((int) $user['id']);
                $notice = $res['ok'] ? 'verification_sent' : 'verification_failed';
                break;

            case 'totp_start':
                $res = \From\Services\AuthService::generateTotpSecret((int) $user['id']);
                if ($res['ok']) {
                    $_SESSION['totp_setup'] = ['secret' => $res['secret'], 'uri' => $res['uri']];
                    $notice = 'totp_setup';
                } else {
                    $notice = 'totp_error';
                }
                break;

            case 'totp_confirm':
                $res = \From\Services\AuthService::confirmTotp((int) $user['id'], (string) ($_POST['code'] ?? ''));
                if ($res['ok']) {
                    unset($_SESSION['totp_setup']);
                    $notice = 'totp_enabled';
                } else {
                    $notice = 'totp_invalid';
                }
                break;

            case 'totp_disable':
                $res = \From\Services\AuthService::disableTotp((int) $user['id'], (string) ($_POST['code'] ?? ''));
                $notice = $res['ok'] ? 'totp_disabled' : 'totp_invalid';
                break;

            case 'revoke_sessions':
                \From\Services\AuthService::revokeAllSessions((int) $user['id']);
                $notice = 'sessions_revoked';
                break;

            case 'add_annotation':
                $res = \From\Services\GrowthService::addAnnotation(
                    (int) ($activeSite['id'] ?? 0),
                    (int) $user['id'],
                    (string) ($_POST['label'] ?? ''),
                    (string) ($_POST['category'] ?? 'note'),
                    (string) ($_POST['happened_on'] ?? gmdate('Y-m-d'))
                );
                $notice = $res['ok'] ? 'annotation_added' : 'annotation_error';
                break;

            case 'delete_annotation':
                \From\Services\GrowthService::deleteAnnotation((int) ($activeSite['id'] ?? 0), (int) ($_POST['id'] ?? 0), (int) $user['id']);
                $notice = 'annotation_deleted';
                break;

            case 'add_goal':
                $res = \From\Services\GrowthService::addGoal(
                    (int) ($activeSite['id'] ?? 0),
                    (int) $user['id'],
                    (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['match_type'] ?? 'path'),
                    (string) ($_POST['match_value'] ?? '')
                );
                $notice = $res['ok'] ? 'goal_added' : 'goal_error';
                break;

            case 'delete_goal':
                \From\Services\GrowthService::deleteGoal((int) ($activeSite['id'] ?? 0), (int) ($_POST['id'] ?? 0), (int) $user['id']);
                $notice = 'goal_deleted';
                break;

            case 'add_alert_rule':
                $res = \From\Services\AlertRuleService::create(
                    (int) $ownerId,
                    (int) ($_POST['site_id'] ?? 0),
                    (string) ($_POST['rule_type'] ?? 'traffic_drop'),
                    (float) ($_POST['threshold'] ?? 0),
                    (int) ($_POST['window_minutes'] ?? 60),
                    (string) ($_POST['channel'] ?? 'both')
                );
                $notice = $res['ok'] ? 'rule_added' : 'rule_error';
                break;

            case 'delete_alert_rule':
                \From\Services\AlertRuleService::delete((int) $ownerId, (int) ($_POST['id'] ?? 0));
                $notice = 'rule_deleted';
                break;

            default:
                $notice = 'unknown';
        }
        header('Location: /app/' . $section . '?notice=' . urlencode($notice));
        exit;
    }

    // ------------------------------------------------------------------------
    // Invoice PDF pembayaran (tenant pemilik atau superadmin).
    // ------------------------------------------------------------------------
    if ($section === 'billing/invoice') {
        $paymentId = (int) ($_GET['id'] ?? 0);
        $payment = $paymentId > 0
            ? (AuthService::isAdmin($user)
                ? \From\Core\Database::fetchOne(
                    'SELECT p.*, u.name AS customer_name, u.email AS customer_email, u.plan_code
                     FROM payment_logs p JOIN users u ON u.id = p.user_id WHERE p.id = ?',
                    [$paymentId]
                )
                : \From\Services\InvoiceService::payment($paymentId, (int) $ownerId))
            : null;
        if ($payment === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Invoice tidak ditemukan.';
            exit;
        }
        \From\Services\InvoiceService::emit($payment);
        exit;
    }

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
    $pageTitle = t('Dashboard');
    $activeNav = $section;

    switch ($section) {
        case 'sites':
            $pageTitle = t('Domains & Snippet');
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
            $pageTitle = t('Uptime & Latency Monitoring');
            $renderView('dashboard/uptime.php', ['user' => $user, 'sites' => $sites, 'activeSite' => $activeSite, 'plan' => $plan]);
            break;

        case 'reports':
            $pageTitle = t('Automated Reporting');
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
                'vitals' => $reportSiteId > 0 ? \From\Services\VitalsService::summary($reportSiteId, 30) : [],
            ]);
            break;

        case 'growth':
            $pageTitle = t('Growth & Alerts');
            $growthSiteId = (int) ($activeSite['id'] ?? 0);
            $growthStart = gmdate('Y-m-d H:i:s', time() - (30 * 86400));
            $renderView('dashboard/growth.php', [
                'user' => $user,
                'sites' => $sites,
                'activeSite' => $activeSite,
                'plan' => $plan,
                'annotations' => $growthSiteId > 0 ? \From\Services\GrowthService::annotations($growthSiteId) : [],
                'goals' => $growthSiteId > 0 ? \From\Services\GrowthService::goals($growthSiteId) : [],
                'funnel' => $growthSiteId > 0 ? \From\Services\GrowthService::funnel($growthSiteId, $growthStart, gmdate('Y-m-d H:i:s')) : ['visitors' => 0, 'goals' => []],
                'alertRules' => \From\Services\AlertRuleService::listForOwner((int) $ownerId),
                'notice' => (string) ($_GET['notice'] ?? ''),
                'error' => (string) ($_GET['err'] ?? ''),
            ]);
            break;

        case 'billing':
            $pageTitle = t('Billing, Quota & Plans');
            $cycleEnd = (string) ($subscription['current_period_end'] ?? gmdate('Y-m-d', time() + (30 * 86400)));
            $renderView('dashboard/billing.php', [
                'user' => $user,
                'sites' => $sites,
                'plan' => $plan,
                'subscription' => $subscription,
                'usage' => $usage,
                'paymentSettings' => $paymentSettings,
                'payments' => \From\Core\Database::fetchAll(
                    'SELECT id, amount, plan_code, payment_method, reference_id, status, created_at FROM payment_logs WHERE user_id = ? ORDER BY id DESC LIMIT 8',
                    [(int) $user['id']]
                ),
                'proration' => \From\Services\PaymentGatewayService::proration(
                    (float) ($plan['price_idr'] ?? 0),
                    (float) (\From\Core\Config::plan('premium')['price_idr'] ?? 0),
                    $cycleEnd
                ),
                'gatewayAutomatic' => \From\Services\PaymentGatewayService::isAutomatic(),
                'selfServiceUpgrade' => \From\Services\SubscriptionService::selfServiceUpgradeAllowed(),
                'trialAvailable' => \From\Services\SubscriptionService::trialAvailable((int) $user['id']),
                'trialDays' => \From\Services\SubscriptionService::trialDays(),
                'trialUsedAt' => \From\Services\SubscriptionService::trialUsedAt((int) $user['id']),
                'paymentEnabled' => \From\Services\SettingsService::paymentEnabled(),
            ]);
            break;

        case 'settings':
            $pageTitle = t('Settings, Security & Team');
            $ownerRow = \From\Core\Database::fetchOne('SELECT email_verified_at, totp_enabled, session_epoch FROM users WHERE id = ?', [(int) $user['id']]);
            $renderView('dashboard/settings.php', [
                'user' => $user,
                'plan' => $plan,
                'sites' => $sites,
                'security' => [
                    'email_verified' => !empty($ownerRow['email_verified_at']),
                    'totp_enabled' => (int) ($ownerRow['totp_enabled'] ?? 0) === 1,
                    'session_epoch' => (int) ($ownerRow['session_epoch'] ?? 0),
                    'require_verification' => (string) \From\Services\SettingsService::get('email.require_verification', '0') === '1',
                    'mail_transport' => \From\Services\MailService::transport(),
                    'totp_setup' => $_SESSION['totp_setup'] ?? null,
                    'role' => (string) ($user['team_role'] ?? 'owner'),
                ],
                'notice' => (string) ($_GET['notice'] ?? ''),
            ]);
            break;

        case 'analytics':
        default:
            $pageTitle = t('Web Analytics');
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
// Route: /demo (interactive live snippet & collector test page)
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
