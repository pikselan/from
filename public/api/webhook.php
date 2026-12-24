<?php
/** From — POST /api/webhook.php (gateway pembayaran, HMAC + idempotensi) */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Database.php';
require_once dirname(__DIR__, 2) . '/src/Security.php';
require_once dirname(__DIR__, 2) . '/src/Plans.php';
require_once dirname(__DIR__, 2) . '/src/AuditLog.php';
require_once dirname(__DIR__, 2) . '/src/Mailer.php';
require_once dirname(__DIR__, 2) . '/src/Usage.php';
require_once dirname(__DIR__, 2) . '/src/Billing.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST') api_error(405, 'Method tidak diizinkan.');
$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 65536) api_error(413, 'Payload terlalu besar.');
$sig = $_SERVER['HTTP_X_FROM_SIGNATURE'] ?? ($_SERVER['HTTP_X_SIGNATURE'] ?? null);
$res = \From\Billing::handleWebhook($raw, is_string($sig) ? $sig : null);
if (empty($res['ok'])) api_error((int) ($res['code'] ?? 400), (string) $res['message']);
api_ok(['duplicate' => (bool) ($res['duplicate'] ?? false)]);
