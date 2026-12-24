<?php
/**
 * From — Bootstrap (PHP 7.3+, tanpa Composer)
 */
declare(strict_types=1);

if (!defined('FROM_BOOTSTRAPPED')) {
    define('FROM_BOOTSTRAPPED', true);

    // Cari config/config.php; fallback ke config.sample.php hanya untuk lokal development
    $cfgFile = __DIR__ . '/../config/config.php';
    if (!is_file($cfgFile)) {
        $cfgFile = __DIR__ . '/../config/config.sample.php';
    }
    $GLOBALS['FROM_CONFIG'] = require $cfgFile;

    spl_autoload_register(function (string $class): void {
        if (strpos($class, 'From\\') !== 0) {
            return;
        }
        $rel = substr($class, 5);
        $path = __DIR__ . '/' . str_replace('\\', '/', $rel) . '.php';
        if (is_file($path)) {
            require_once $path;
        }
    });

    date_default_timezone_set($GLOBALS['FROM_CONFIG']['timezone'] ?? 'Asia/Jakarta');
    mb_internal_encoding('UTF-8');

    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.cookie_secure', !empty($GLOBALS['FROM_CONFIG']['cookie_secure']) ? '1' : '0');
    ini_set('session.gc_maxlifetime', (string) ((int) ($GLOBALS['FROM_CONFIG']['session_days'] ?? 14) * 86400));
}

/** @return array<string,mixed>|mixed */
function from_config(?string $key = null)
{
    $cfg = $GLOBALS['FROM_CONFIG'] ?? [];
    return $key === null ? $cfg : ($cfg[$key] ?? null);
}

function from_log(string $message, string $level = 'info'): void
{
    $dir = ($GLOBALS['FROM_CONFIG']['base_path'] ?? dirname(__DIR__)) . '/storage/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $file = $dir . '/from-' . gmdate('Y-m-d') . '.log';
    // Satu file per hari (hemat inode), rotasi via cron/retention
    @file_put_contents($file, '[' . gmdate('Y-m-d H:i:s') . '] [' . strtoupper($level) . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function from_url(string $path = ''): string
{
    return rtrim(from_config()['app_url'], '/') . '/' . ltrim($path, '/');
}

function redirect(string $path): void
{
    header('Location: ' . (strpos($path, 'http') === 0 ? $path : from_url($path)), true, 302);
    exit;
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(\From\Security::csrfToken()) . '">';
}

function from_flash(?string $key = null, $value = null)
{
    if ($value !== null) {
        $_SESSION['flash'][$key] = $value;
        return null;
    }
    if ($key === null) {
        $all = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $all;
    }
    $v = $_SESSION['flash'][$key] ?? null;
    unset($_SESSION['flash'][$key]);
    return $v;
}

/** Kontrak JSON error yang konsisten untuk seluruh API. */
function api_error(int $status, string $message, $details = null): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $payload = ['ok' => false, 'error' => ['code' => $status, 'message' => $message]];
    if ($details !== null) {
        $payload['error']['details'] = $details;
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_ok(array $data = [], int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(array_merge(['ok' => true], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Baca body JSON pada endpoint API. */
function api_input(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        $cached = $_POST;
        return $cached;
    }
    $decoded = json_decode($raw, true);
    $cached = is_array($decoded) ? $decoded : $_POST;
    return $cached;
}

/**Proteksi CSRF untuk endpoint JSON (header X-CSRF-Token atau field _csrf). */
function api_csrf_require(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!$token) {
        $in = api_input();
        $token = $in['_csrf'] ?? null;
    }
    if (!is_string($token) || !\From\Security::csrfCheck($token)) {
        api_error(403, 'Token CSRF tidak valid atau sudah kedaluwarsa.');
    }
}

function from_view(string $name, array $vars = []): void
{
    extract($vars, EXTR_SKIP);
    $file = __DIR__ . '/../views/' . $name . '.php';
    if (!is_file($file)) {
        throw new \RuntimeException('View tidak ditemukan: ' . $name);
    }
    require $file;
}
