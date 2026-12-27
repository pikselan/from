<?php

declare(strict_types=1);

/**
 * Global bootstrap for From application (PHP 8.1+, strict_types=1).
 */

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('From requires PHP 8.1 or newer. Current version: ' . PHP_VERSION);
}

$rootDir = dirname(__DIR__);

// PSR-4-like lightweight autoloader strictly inside src/
spl_autoload_register(static function (string $class) use ($rootDir): void {
    if (!str_starts_with($class, 'From\\')) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, 5));
    $path = $rootDir . '/src/' . $relative . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

$configArray = require $rootDir . '/config/config.php';
From\Core\Config::init($configArray);

date_default_timezone_set((string) From\Core\Config::get('app.timezone', 'Asia/Jakarta'));

// Ensure private storage subdirectories exist cleanly
$storageDir = (string) From\Core\Config::get('app.storage_dir');
foreach (['cache', 'geoip', 'locks', 'logs', 'backups'] as $sub) {
    $dir = $storageDir . '/' . $sub;
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
}

// Configure secure session if running in web context and not started.
// When FROM_ANONYMOUS_COLLECTOR is true (api/collect.php), only attach an existing session cookie
// so anonymous visitor pings never create empty session files per event.
$sessionName = (string) From\Core\Config::get('security.session_name', 'FROMSESSID');
$isCollectorAnonymous = defined('FROM_ANONYMOUS_COLLECTOR') && FROM_ANONYMOUS_COLLECTOR;
$hasSessionCookie = isset($_COOKIE[$sessionName]) && is_string($_COOKIE[$sessionName]) && $_COOKIE[$sessionName] !== '';
$shouldStartSession = !$isCollectorAnonymous || $hasSessionCookie;
if (PHP_SAPI !== 'cli' && !(defined('FROM_CLI_MODE') && FROM_CLI_MODE) && session_status() === PHP_SESSION_NONE && !(defined('FROM_NO_SESSION') && FROM_NO_SESSION) && $shouldStartSession) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $sameSite = strtolower((string) From\Core\Config::get('security.session_samesite', 'Lax'));
    $previewSuffix = strtolower((string) From\Core\Config::get('security.preview_host_suffix', ''));
    $hostHeader = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    // Sandbox preview hosts are rendered inside a cross-site iframe: Lax cookies are dropped there,
    // so the session cookie must be SameSite=None (+ Secure) for those hosts only.
    if ($previewSuffix !== '' && $hostHeader !== '' && str_ends_with($hostHeader, $previewSuffix)) {
        $sameSite = 'none';
        $isHttps = true;
    }
    if (!in_array($sameSite, ['lax', 'strict', 'none'], true)) {
        $sameSite = 'lax';
    }
    if ($sameSite === 'none') {
        $isHttps = true; // browsers reject SameSite=None without Secure
    }
    session_name($sessionName);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => ucfirst($sameSite),
    ]);
    session_start();
}

// Pelokalan antarmuka (English default, Bahasa Indonesia opsional).
From\Core\I18n::init();
