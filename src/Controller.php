<?php
declare(strict_types=1);

namespace From;

final class Controller
{
    public function handle(string $uri, string $method): void
    {
        if ($method === 'POST') {
            Security::csrfRequireForm();
            $action = (string) ($_POST['action'] ?? '');
            $this->post($action);
            return;
        }

        if ($uri === '/' || $uri === '/login') {
            if (Auth::current()) {
                redirect('dashboard');
            }
            from_view('auth/login', ['error' => from_flash('error'), 'success' => from_flash('success')]);
            return;
        }
        if ($uri === '/register') {
            if (Auth::current()) {
                redirect('dashboard');
            }
            from_view('auth/register', ['error' => from_flash('error')]);
            return;
        }
        if ($uri === '/forgot') {
            from_view('auth/forgot', ['error' => from_flash('error'), 'success' => from_flash('success')]);
            return;
        }
        if (preg_match('#^/reset/([a-f0-9]{64})$#', $uri, $m)) {
            from_view('auth/reset', ['token' => $m[1], 'error' => from_flash('error')]);
            return;
        }
        if (preg_match('#^/share/([a-f0-9]{40})$#', $uri, $m)) {
            $this->pageShare($m[1]);
            return;
        }

        $user = Auth::requireUser();

        $pages = [
            '/dashboard' => ['dashboard/overview', 'Ringkasan'],
            '/domains'   => ['dashboard/domains', 'Domain'],
            '/analytics' => ['dashboard/analytics', 'Analitik'],
            '/audits'    => ['dashboard/audits', 'Diagnostik'],
            '/uptime'    => ['dashboard/uptime', 'Uptime'],
            '/billing'   => ['dashboard/billing', 'Langganan & Billing'],
            '/settings'  => ['dashboard/settings', 'Pengaturan'],
        ];
        if (isset($pages[$uri])) {
            $this->renderPage($user, $pages[$uri][0], $pages[$uri][1], trim($uri, '/'));
            return;
        }
        http_response_code(404);
        $this->renderPage($user, 'dashboard/overview', 'Halaman tidak ditemukan', 'dashboard', ['not_found' => true]);
    }

    private function renderPage(array $user, string $view, string $title, string $active, array $vars = []): void
    {
        $success = from_flash('success');
        from_view('dashboard/layout', [
            'user' => $user,
            'title' => $title,
            'active' => $active,
            'bodyView' => $view,
            'vars' => array_merge(['user' => $user], $vars),
            'flash' => $success ? ['success' => $success] : [],
        ]);
    }

    private function post(string $action): void
    {
        $user = Auth::current();
        $back = (string) ($_POST['_back'] ?? 'dashboard');
        $back = preg_match('#^[a-z0-9/_-]+$#', $back) ? $back : 'dashboard';

        switch ($action) {
            case 'register':
                $res = Auth::register((string) ($_POST['name'] ?? ''), (string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
                if (!$res['ok']) {
                    from_flash('error', $res['message']);
                    redirect('register');
                }
                from_flash('success', 'Akun From berhasil dibuat. Selamat datang!');
                redirect('dashboard');

            case 'login':
                $res = Auth::login((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
                if (!$res['ok']) {
                    from_flash('error', $res['message']);
                    redirect('login');
                }
                redirect('dashboard');

            case 'logout':
                Auth::logout();
                redirect('login');

            case 'forgot':
                $ok = Auth::requestReset((string) ($_POST['email'] ?? ''));
                if (!$ok) {
                    from_flash('error', 'Terlalu banyak permintaan. Coba lagi dalam 15 menit.');
                    redirect('forgot');
                }
                from_flash('success', 'Jika email terdaftar, tautan reset sudah dikirim (berlaku 1 jam).');
                redirect('forgot');

            case 'reset':
                $res = Auth::resetPassword((string) ($_POST['token'] ?? ''), (string) ($_POST['password'] ?? ''));
                if (!$res['ok']) {
                    from_flash('error', $res['message']);
                    redirect('reset/' . (string) ($_POST['token'] ?? ''));
                }
                from_flash('success', 'Kata sandi berhasil diperbarui. Silakan masuk.');
                redirect('login');
        }

        if (!$user) {
            api_error(401, 'Sesi berakhir. Silakan masuk kembali.');
        }
        $uid = (int) $user['id'];
        $plan = (string) $user['plan_code'];

        switch ($action) {
            case 'site_create':
                $res = Sites::create($uid, (string) ($_POST['domain'] ?? ''), $plan, (string) ($_POST['timezone'] ?? 'Asia/Jakarta'));
                $this->flashResult($res, $back, 'Domain berhasil ditambahkan.');
                break;

            case 'site_update':
                $res = Sites::update($uid, (int) ($_POST['site_id'] ?? 0), (string) ($_POST['domain'] ?? ''), (string) ($_POST['timezone'] ?? 'Asia/Jakarta'));
                $this->flashResult($res, $back, 'Domain berhasil diperbarui.');
                break;

            case 'site_archive':
                $res = Sites::setActive($uid, (int) ($_POST['site_id'] ?? 0), false, $plan);
                $this->flashResult($res, $back, 'Domain diarsipkan.');
                break;

            case 'site_activate':
                $res = Sites::setActive($uid, (int) ($_POST['site_id'] ?? 0), true, $plan);
                $this->flashResult($res, $back, 'Domain diaktifkan.');
                break;

            case 'site_delete':
                $res = Sites::delete($uid, (int) ($_POST['site_id'] ?? 0));
                $this->flashResult($res, $back, 'Domain dan data terkait dihapus permanen.');
                break;

            case 'site_select_active':
                $keep = isset($_POST['keep']) && is_array($_POST['keep']) ? $_POST['keep'] : [];
                $res = Sites::selectActive($uid, $keep, $plan);
                $this->flashResult($res, $back, 'Pilihan domain aktif berhasil disimpan.');
                break;

            case 'toggle_self_exclude':
                $on = (string) ($_POST['value'] ?? '0') === '1' ? 1 : 0;
                Database::q('UPDATE users SET self_exclude = ? WHERE id = ?', [$on, $uid]);
                AuditLog::record('user.self_exclude_toggle', ['enabled' => (bool) $on], $uid);
                from_flash('success', $on ? 'Self-exclusion diaktifkan. Pasang tag opt-out di situs Anda.' : 'Self-exclusion dinonaktifkan.');
                redirect($back);

            case 'share_create':
                $res = Sites::createShareLink($uid, (int) ($_POST['site_id'] ?? 0), (string) ($_POST['label'] ?? ''), $plan);
                $this->flashResult($res, 'domains', 'Share link read-only berhasil dibuat.');
                break;

            case 'share_revoke':
                $res = Sites::revokeShareLink($uid, (int) ($_POST['id'] ?? 0));
                $this->flashResult($res, 'domains', 'Share link dicabut.');
                break;

            case 'change_password':
                $res = Auth::changePassword($uid, (string) ($_POST['current_password'] ?? ''), (string) ($_POST['new_password'] ?? ''));
                $this->flashResult($res, 'settings', 'Kata sandi berhasil diganti.');
                break;

            case 'save_alert_settings':
                $url = trim((string) ($_POST['webhook_url'] ?? ''));
                if ($url !== '') {
                    if (!Plans::allows($plan, 'webhook_alerts')) {
                        from_flash('error', 'Webhook alert hanya tersedia pada paket Premium.');
                        redirect($back);
                    }
                    if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
                        from_flash('error', 'URL webhook wajib menggunakan HTTPS.');
                        redirect($back);
                    }
                    // Validasi SSRF sebelum menyimpan (probe guard)
                    try {
                        Security::validateTargetUrl($url);
                    } catch (SecurityException $e) {
                        from_flash('error', 'URL webhook ditolak: ' . $e->getMessage());
                        redirect($back);
                    }
                    Database::q('UPDATE users SET webhook_url_enc = ? WHERE id = ?', [Security::encrypt($url), $uid]);
                }
                $freq = (string) ($_POST['digest_frequency'] ?? 'none');
                if (!in_array($freq, ['none', 'weekly', 'daily'], true)) $freq = 'none';
                if ($freq === 'daily' && !Plans::allows($plan, 'custom_events')) $freq = 'weekly';
                Database::q('UPDATE users SET digest_frequency = ? WHERE id = ?', [$freq, $uid]);
                AuditLog::record('user.alert_settings', ['webhook_updated' => $url !== '', 'digest' => $freq], $uid);
                from_flash('success', 'Pengaturan alert disimpan.');
                redirect($back);

            case 'billing_change_plan':
                $newPlan = (string) ($_POST['plan_code'] ?? '');
                $res = Billing::applyPlan($uid, $newPlan);
                if (!$res['ok']) {
                    from_flash('error', $res['message'] ?? 'Gagal mengubah paket.');
                } else {
                    $msg = 'Paket berhasil diubah ke ' . Plans::get($newPlan)['name'] . '.';
                    if ($res['archived']) {
                        $msg .= ' ' . count($res['archived']) . ' domain berlebih diarsipkan (dapat dipilih ulang di halaman Domain).';
                    }
                    from_flash('success', $msg);
                }
                redirect('billing');

            case 'billing_pay':
                $pCode = (string) ($_POST['plan_code'] ?? '');
                $ref = strtoupper(trim((string) ($_POST['reference_id'] ?? '')));
                if (!isset(Plans::all()[$pCode]) || $pCode === 'free' || !preg_match('/^[A-Z0-9._-]{4,120}$/', $ref)) {
                    from_flash('error', 'Paket atau reference_id tidak valid.');
                    redirect('billing');
                }
                $exists = Database::one('SELECT * FROM payment_logs WHERE reference_id = ?', [$ref]);
                if ($exists) {
                    from_flash('error', 'Reference_id sudah terdaftar.');
                    redirect('billing');
                }
                Database::insert('payment_logs', [
                    'user_id' => $uid, 'amount' => (int) Plans::get($pCode)['price'],
                    'plan_code' => $pCode, 'payment_method' => 'manual', 'reference_id' => $ref, 'status' => 'pending',
                ]);
                AuditLog::record('billing.payment_submitted', ['plan' => $pCode, 'reference_id' => $ref], $uid);
                from_flash('success', 'Pembayaran dicatat dengan status pending. Setelah verifikasi, paket aktif otomatis.');
                redirect('billing');

            case 'billing_verify_manual':
                $res = Billing::verifyManualPayment($uid, (string) ($_POST['reference_id'] ?? ''));
                $this->flashResult($res, 'billing', 'Pembayaran terverifikasi, paket aktif.');
                break;

            case 'api_key_create':
                if (!Plans::allows($plan, 'read_api')) {
                    from_flash('error', 'API key hanya tersedia pada paket Premium.');
                    redirect('settings');
                }
                $rawKey = Security::randomToken(30); // 60 char
                Database::insert('api_keys', [
                    'user_id' => $uid,
                    'name' => substr(trim((string) ($_POST['name'] ?? 'API Key')) ?: 'API Key', 0, 100),
                    'key_hash' => hash('sha256', $rawKey),
                ]);
                AuditLog::record('api_key.create', ['name' => (string) ($_POST['name'] ?? '')], $uid);
                from_flash('success', 'API key baru: ' . $rawKey . ' — salin sekarang, hanya hash yang disimpan.');
                redirect('settings');

            case 'api_key_revoke':
                Database::q('UPDATE api_keys SET revoked_at = ? WHERE id = ? AND user_id = ?', [Database::now(), (int) ($_POST['id'] ?? 0), $uid]);
                AuditLog::record('api_key.revoke', ['id' => (int) ($_POST['id'] ?? 0)], $uid);
                from_flash('success', 'API key dicabut.');
                redirect('settings');

            case 'team_add':
                if (!Plans::allows($plan, 'team')) {
                    from_flash('error', 'Multi-user hanya tersedia pada paket Premium.');
                    redirect('settings');
                }
                $email = strtolower(trim((string) ($_POST['email'] ?? '')));
                $member = filter_var($email, FILTER_VALIDATE_EMAIL)
                    ? Database::one('SELECT id, email FROM users WHERE email = ?', [$email]) : null;
                if (!$member || (int) $member['id'] === $uid) {
                    from_flash('error', 'Anggota harus sudah memiliki akun From (bukan akun sendiri).');
                    redirect('settings');
                }
                $role = (string) ($_POST['role'] ?? 'viewer') === 'analyst' ? 'analyst' : 'viewer';
                Database::q(
                    'INSERT INTO team_members (owner_user_id, member_user_id, role) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE role = VALUES(role)',
                    [$uid, (int) $member['id'], $role]
                );
                AuditLog::record('team.add', ['email' => $email, 'role' => $role], $uid);
                from_flash('success', $email . ' ditambahkan ke tim (akses baca).');
                redirect('settings');

            case 'team_remove':
                Database::q('DELETE FROM team_members WHERE id = ? AND owner_user_id = ?', [(int) ($_POST['id'] ?? 0), $uid]);
                AuditLog::record('team.remove', ['id' => (int) ($_POST['id'] ?? 0)], $uid);
                from_flash('success', 'Anggota tim dihapus.');
                redirect('settings');

            default:
                from_flash('error', 'Aksi tidak dikenal.');
                redirect($back);
        }
    }

    private function flashResult(array $res, string $back, string $okMsg): void
    {
        if (empty($res['ok'])) {
            from_flash('error', $res['message'] ?? 'Aksi gagal.');
        } else {
            from_flash('success', $okMsg);
        }
        redirect($back);
    }

    private function pageShare(string $token): void
    {
        $share = Sites::shareByToken($token);
        if (!$share) {
            http_response_code(404);
            exit('Share link tidak valid atau telah dicabut.');
        }
        from_view('dashboard/share', ['share' => $share, 'watermark' => Plans::allows($share['plan_code'], 'watermark')]);
    }
}
