<?php
/** From — POST /api/billing.php (ganti paket / verifikasi pembayaran manual) */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/Bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Database.php';
require_once dirname(__DIR__, 2) . '/src/Security.php';
require_once dirname(__DIR__, 2) . '/src/Session.php';
require_once dirname(__DIR__, 2) . '/src/Plans.php';
require_once dirname(__DIR__, 2) . '/src/AuditLog.php';
require_once dirname(__DIR__, 2) . '/src/Mailer.php';
require_once dirname(__DIR__, 2) . '/src/Usage.php';
require_once dirname(__DIR__, 2) . '/src/Auth.php';
require_once dirname(__DIR__, 2) . '/src/Billing.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST') api_error(405, 'Method tidak diizinkan.');
api_csrf_require();
$user = \From\Auth::current();
if (!$user) api_error(401, 'Autentikasi diperlukan.');
$in = api_input();
$action = (string) ($in['action'] ?? '');
$uid = (int) $user['id'];

if ($action === 'change_plan') {
    $newPlan = (string) ($in['plan_code'] ?? '');
    $keep = isset($in['keep_site_ids']) && is_array($in['keep_site_ids']) ? $in['keep_site_ids'] : [];
    $res = \From\Billing::applyPlan($uid, $newPlan, $keep);
    if (!$res['ok']) api_error(400, (string) $res['message']);
    api_ok(['plan_code' => $newPlan, 'archived' => $res['archived']]);
}
if ($action === 'pay') {
    $plan = (string) ($in['plan_code'] ?? '');
    if (!isset(\From\Plans::all()[$plan]) || $plan === 'free') api_error(400, 'Paket tidak valid.');
    $ref = strtoupper(trim((string) ($in['reference_id'] ?? '')));
    if ($ref === '' || !preg_match('/^[A-Z0-9._-]{4,120}$/', $ref)) api_error(400, 'Nomor referensi pembayaran tidak valid.');
    $price = (int) \From\Plans::get($plan)['price'];
    // Idempoten: reference_id UNIQUE di payment_logs
    $existing = \From\Database::one('SELECT * FROM payment_logs WHERE reference_id = ?', [$ref]);
    if ($existing) {
        if ((int) $existing['user_id'] !== $uid) api_error(403, 'Referensi pembayaran sudah dipakai akun lain.');
        api_ok(['already_exists' => true, 'status' => $existing['status']]);
    }
    \From\Database::insert('payment_logs', [
        'user_id'        => $uid,
        'amount'         => $price,
        'plan_code'      => $plan,
        'payment_method' => 'manual',
        'reference_id'   => $ref,
        'status'         => 'pending',
    ]);
    \From\AuditLog::record('billing.payment_submitted', ['plan' => $plan, 'reference_id' => $ref], $uid);
    api_ok(['status' => 'pending', 'message' => 'Pembayaran dicatat. Setelah verifikasi (manual/webhook gateway), paket akan aktif.'], 201);
}
if ($action === 'verify_manual') {
    // Hanya admin (token rahasia) yang boleh memverifikasi pembayaran manual;
    // pengguna biasa TIDAK dapat mengaktifkan paketnya sendiri.
    $adminToken = (string) \from_config('payment_admin_token');
    $given = (string) ($_SERVER['HTTP_X_FROM_ADMIN_TOKEN'] ?? '');
    if ($adminToken === '' || $given === '' || !hash_equals($adminToken, $given)) {
        api_error(403, 'Verifikasi manual hanya dapat dilakukan administrator.');
    }
    $targetUid = (int) ($in['user_id'] ?? $uid);
    $ref = (string) ($in['reference_id'] ?? '');
    $res = \From\Billing::verifyManualPayment($targetUid, $ref);
    if (!$res['ok']) api_error(400, (string) $res['message']);
    api_ok($res);
}
api_error(400, 'Aksi billing tidak dikenal.');
