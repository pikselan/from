<?php

declare(strict_types=1);

/**
 * From — Idempotent Payment & Subscription Webhook Endpoint
 * Endpoint: POST /api/billing-webhook.php
 *
 * Server-to-server webhook protected by HMAC-SHA256 (X-From-Signature) or X-From-Webhook-Secret.
 * Idempotent on reference_id via UNIQUE key on payment_logs.reference_id.
 */

define('FROM_NO_SESSION', true);
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use From\Core\Response;
use From\Services\BillingService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', 'Webhook billing hanya menerima metode POST.', 405);
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody)) {
    $rawBody = '';
}
if (strlen($rawBody) > 65536) {
    Response::error('PAYLOAD_TOO_LARGE', 'Payload webhook terlalu besar.', 413);
}

$body = json_decode($rawBody, true);
if (!is_array($body)) {
    Response::error('INVALID_JSON', 'Body webhook harus berupa JSON valid.', 400);
}

$sig = (string) ($_SERVER['HTTP_X_FROM_SIGNATURE'] ?? $_SERVER['HTTP_X_SIGNATURE'] ?? '');
$secret = (string) ($_SERVER['HTTP_X_FROM_WEBHOOK_SECRET'] ?? $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? '');

try {
    $res = BillingService::processBillingWebhook($body, $rawBody, $sig, $secret);
    Response::json($res, $res['idempotent_replay'] ? 200 : 201);
} catch (\RuntimeException $e) {
    if ($e->getMessage() === 'UNAUTHORIZED_WEBHOOK') {
        Response::error('UNAUTHORIZED', 'Signature atau secret webhook billing tidak valid.', 401);
    }
    Response::error('SERVER_ERROR', 'Gagal memproses webhook billing.', 500);
} catch (\InvalidArgumentException $e) {
    Response::error('VALIDATION_ERROR', $e->getMessage(), 400);
} catch (\Throwable $e) {
    \From\Core\Logger::error('billing-webhook', 'Error in /api/billing-webhook.php', ['error' => $e->getMessage()]);
    Response::error('SERVER_ERROR', 'Terjadi kesalahan internal pada webhook billing.', 500);
}
