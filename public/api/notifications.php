<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Response;
use From\Core\Security;
use From\Services\AuthService;
use From\Services\NotificationService;

$user = AuthService::requireApiUser();
$ownerId = (int) $user['tenant_owner_id'];
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    Response::json([
        'unread_count' => NotificationService::unreadCount($ownerId),
        'notifications' => NotificationService::listForUser($ownerId, 25),
    ]);
}

if ($method === 'POST') {
    $body = Response::requestBody();
    Security::requireCsrf(isset($body['_csrf']) ? (string) $body['_csrf'] : null);
    $action = (string) ($body['action'] ?? 'mark_all_read');
    if ($action === 'mark_all_read') {
        NotificationService::markAllRead($ownerId);
        Response::json(['marked' => true, 'unread_count' => 0]);
    }
    Response::error('INVALID_ACTION', 'Aksi notifikasi tidak dikenali.', 400);
}

Response::error('METHOD_NOT_ALLOWED', 'Metode HTTP tidak didukung.', 405);
