<?php

declare(strict_types=1);

/**
 * From — Privacy-First Collector Endpoint
 * Endpoint: POST /api/collect.php (and OPTIONS /api/collect.php)
 *
 * Hard Invariants enforced:
 *   - #1 Daily rotating IP hash (no raw IP stored)
 *   - #4 Strict Origin/Referer domain check + strict CORS
 *   - #5 Anti-Boncos + 2–3 day grace period before 429 pause
 *   - #6 Locked/archived domains rejected with 403
 */

define('FROM_ANONYMOUS_COLLECTOR', true);
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Response;
use From\Core\Security;
use From\Services\CollectorService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'OPTIONS') {
    CollectorService::handlePreflight();
}

if ($method !== 'POST') {
    Response::collectorSecurityHeaders();
    Security::applyStrictCors(null);
    Response::error('METHOD_NOT_ALLOWED', 'Collector hanya menerima metode POST dan OPTIONS.', 405);
}

// Read raw request body (hard limit 16 KB to prevent abuse)
$raw = file_get_contents('php://input');
if (!is_string($raw)) {
    $raw = '';
}
if (strlen($raw) > 16384) {
    Response::collectorSecurityHeaders();
    Security::applyStrictCors(null);
    Response::error('PAYLOAD_TOO_LARGE', 'Ukuran payload collector melebihi batas 16 KB.', 413);
}

$body = [];
$trimmed = trim($raw);
if ($trimmed !== '') {
    $decoded = json_decode($trimmed, true);
    if (is_array($decoded)) {
        $body = $decoded;
    } elseif (!empty($_POST) && is_array($_POST)) {
        $body = $_POST;
    } else {
        // Malformed payload
        Response::collectorSecurityHeaders();
        Security::applyStrictCors(null);
        Response::error('INVALID_JSON', 'Body request harus berupa JSON atau form payload yang valid.', 400);
    }
} elseif (!empty($_POST) && is_array($_POST)) {
    $body = $_POST;
}

try {
    CollectorService::collect($body);
} catch (\Throwable $e) {
    \From\Core\Logger::error('collector', 'Unhandled collector error', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Terjadi kesalahan internal saat memproses event.', 500);
}
