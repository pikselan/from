<?php

declare(strict_types=1);

/**
 * Shared-hosting fallback entrypoint (when DocumentRoot points to repository root instead of public/).
 * Strictly delegates to public/index.php without exposing private directories.
 */
$uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$blocked = ['/config', '/src', '/storage', '/database', '/cron', '/scripts', '/tests', '/tools', '/.env', '/.git', '/progress.md'];
if (is_string($uri)) {
    foreach ($blocked as $prefix) {
        if (str_starts_with($uri, $prefix)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            exit('403 Forbidden');
        }
    }
}

$_SERVER['DOCUMENT_ROOT'] = __DIR__ . '/public';
require __DIR__ . '/public/index.php';
