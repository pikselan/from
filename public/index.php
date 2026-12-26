<?php
/**
 * From — Front Controller (cPanel shared hosting, tanpa framework)
 */
declare(strict_types=1);
use From\Security;
use From\Session;

require_once dirname(__DIR__) . '/src/Bootstrap.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Security.php';
require_once dirname(__DIR__) . '/src/Session.php';
require_once dirname(__DIR__) . '/src/Plans.php';
require_once dirname(__DIR__) . '/src/AuditLog.php';
require_once dirname(__DIR__) . '/src/Mailer.php';
require_once dirname(__DIR__) . '/src/Auth.php';
require_once dirname(__DIR__) . '/src/Sites.php';
require_once dirname(__DIR__) . '/src/Controller.php';

Session::start();
Security::csrfToken(); // pastikan token tersedia di setiap halaman

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$uri = rawurldecode((string) $uri);
$uri = '/' . trim($uri, '/');
if (strpos($uri, '/api/') === 0 || $uri === '/t.js' || strpos($uri, '/assets/') === 0) {
    http_response_code(404);
    exit('Not found');
}

try {
    (new \From\Controller())->handle($uri, $_SERVER['REQUEST_METHOD'] ?? 'GET');
} catch (\Throwable $e) {
    from_log('Web error [' . $uri . ']: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(), 'error');
    http_response_code(500);
    echo '<!doctype html><meta charset="utf-8"><title>Error — From</title>'
       . '<div style="font-family:system-ui;padding:48px;max-width:640px;margin:auto">'
       . '<h1>Terjadi kesalahan</h1><p>Silakan muat ulang halaman. Jika berlanjut, hubungi administrator.</p></div>';
}
