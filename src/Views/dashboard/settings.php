<?php

declare(strict_types=1);

use From\Core\Security;
use From\Services\BillingService;
use From\Services\SiteService;

/** @var array<string, mixed> $user */
/** @var array<string, mixed> $plan */

$csrfToken = Security::csrfToken();
$ownerId = (int) $user['tenant_owner_id'];
$apiKeys = BillingService::listApiKeys($ownerId);
$teamMembers = BillingService::listTeamMembers($ownerId);
$auditLogs = BillingService::getAuditLogs($ownerId, 25);
$sites = SiteService::listSites($ownerId);
$digestOptions = is_array($plan['digest_options'] ?? null) ? $plan['digest_options'] : ['none'];
$currentDigest = (string) ($user['digest_frequency'] ?? 'none');
?>

<div class="mb-6">
    <h2 class="text-lg font-bold text-slate-900 dark:text-white"><?= t('Account settings, integrations & security') ?></h2>
    <p class="text-xs text-slate-500 dark:text-slate-400">
        <?= t('Active plan:') ?> <strong><?= Security::e((string) $plan['name']) ?></strong> &middot; <?= t('Webhook secrets are AES-256-GCM encrypted and every action is written to the audit log.') ?>
    </p>
</div>

<div class="grid gap-5 lg:grid-cols-2 mb-6">
    <!-- Profile & Privacy Self-Exclusion -->
    <div class="from-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-4"><?= t('Profile, privacy & email digest') ?></h3>
        <form id="profileForm" class="space-y-3 text-xs">
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('Name') ?></label>
                <input type="text" name="name" value="<?= Security::e((string) $user['name']) ?>" class="from-input" required>
            </div>
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300">Email</label>
                <input type="email" value="<?= Security::e((string) $user['email']) ?>" class="from-input opacity-60" disabled>
            </div>
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('Email digest frequency') ?></label>
                <select name="digest_frequency" class="from-input">
                    <option value="none" <?= $currentDigest === 'none' ? 'selected' : '' ?>><?= t('Off') ?></option>
                    <?php if (in_array('daily', $digestOptions, true)): ?>
                        <option value="daily" <?= $currentDigest === 'daily' ? 'selected' : '' ?>><?= t('Daily (Premium)') ?></option>
                    <?php endif; ?>
                    <?php if (in_array('weekly', $digestOptions, true)): ?>
                        <option value="weekly" <?= $currentDigest === 'weekly' ? 'selected' : '' ?>><?= t('Weekly') ?></option>
                    <?php endif; ?>
                </select>
                <?php if ($plan['code'] === 'free'): ?>
                    <p class="mt-1 text-[11px] text-slate-400"><?= t('Email digests are available from Starter (weekly) and Premium (daily/weekly).') ?></p>
                <?php endif; ?>
            </div>
            <label class="flex items-center gap-2 text-slate-700 dark:text-slate-300">
                <input type="checkbox" name="self_excluded" value="1" <?= !empty($user['self_excluded']) ? 'checked' : '' ?> class="rounded border-slate-300">
                <?= t('Exclude visits from this device (cookie') ?> <code class="font-mono">from_ignore=1</code>)
            </label>
            <button type="submit" class="from-btn-primary text-xs"><?= t('Save profile') ?></button>
        </form>
    </div>

    <!-- Change Password -->
    <div class="from-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-4"><?= t('Change password') ?></h3>
        <form id="passwordForm" class="space-y-3 text-xs">
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('Current password') ?></label>
                <input type="password" name="current_password" class="from-input" required>
            </div>
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('New password (min. 8 characters)') ?></label>
                <input type="password" name="new_password" minlength="8" class="from-input" required>
            </div>
            <button type="submit" class="from-btn-secondary text-xs"><?= t('Update password') ?></button>
        </form>
    </div>
</div>

<!-- Premium Integrations: Webhook (Encrypted), Read-Only API Keys, Team & Custom CNAME -->
<div class="grid gap-5 lg:grid-cols-2 mb-6">
    <!-- Encrypted Webhook Alerts (Premium) -->
    <div class="from-card p-5">
        <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold text-slate-900 dark:text-white"><?= t('Webhook alerts (AES-256-GCM)') ?></h3>
            <span class="from-badge <?= !empty($plan['webhook_alerts']) ? 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400' ?>">
                <?= !empty($plan['webhook_alerts']) ? t('On (Premium)') : t('Premium only') ?>
            </span>
        </div>
        <p class="text-xs text-slate-500 dark:text-slate-400 mb-3">
            <?= t('Sends downtime & SSL expiry notifications signed with HMAC-SHA256 (') ?><code class="font-mono">X-From-Signature</code>). <?= t('Private and localhost URLs are rejected by the SSRF guard.') ?>
        </p>
        <form id="webhookForm" class="space-y-3 text-xs">
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('Webhook URL (public HTTPS)') ?></label>
                <input type="url" name="webhook_url" placeholder="https://hooks.example.com/from-alerts" class="from-input font-mono"
                       <?= empty($plan['webhook_alerts']) ? 'disabled' : '' ?>>
            </div>
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('Signing secret (optional, stored encrypted)') ?></label>
                <input type="password" name="webhook_secret" placeholder="whsec_..." class="from-input font-mono"
                       <?= empty($plan['webhook_alerts']) ? 'disabled' : '' ?>>
            </div>
            <button type="submit" class="from-btn-primary text-xs" <?= empty($plan['webhook_alerts']) ? 'disabled' : '' ?>><?= t('Save encrypted webhook') ?></button>
        </form>
    </div>

    <!-- Read-Only API Keys (Premium) -->
    <div class="from-card p-5">
        <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold text-slate-900 dark:text-white"><?= t('Read-only API key') ?> (<code class="font-mono">/api/stats.php</code>)</h3>
            <span class="from-badge <?= !empty($plan['api_key']) ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400' ?>">
                <?= !empty($plan['api_key']) ? t('On (Premium)') : t('Premium only') ?>
            </span>
        </div>
        <form id="apiKeyForm" class="flex gap-2 mb-3 text-xs">
            <input type="text" name="name" placeholder="<?= Security::e(t('API key name (e.g. Metabase / BI)')) ?>" class="from-input" <?= empty($plan['api_key']) ? 'disabled' : '' ?>>
            <button type="submit" class="from-btn-primary text-xs shrink-0" <?= empty($plan['api_key']) ? 'disabled' : '' ?>><?= t('Create key') ?></button>
        </form>
        <div id="newApiKeyBanner" class="hidden mb-3 rounded-lg bg-emerald-50 p-3 text-xs dark:bg-emerald-950/40">
            <div class="font-semibold text-emerald-800 dark:text-emerald-300"><?= t('Store this API key now (shown only once):') ?></div>
            <code id="newApiKeyVal" class="mt-1 block break-all font-mono font-bold text-emerald-900 dark:text-emerald-200"></code>
        </div>
        <?php if ($apiKeys === []): ?>
            <p class="text-xs text-slate-400"><?= t('No API key created yet.') ?></p>
        <?php else: ?>
            <div class="space-y-2 text-xs">
                <?php foreach ($apiKeys as $k): ?>
                    <div class="flex items-center justify-between rounded-lg border border-slate-100 px-3 py-2 dark:border-slate-800">
                        <div>
                            <div class="font-semibold text-slate-800 dark:text-slate-200"><?= Security::e((string) $k['name']) ?></div>
                            <div class="font-mono text-[11px] text-slate-400"><?= Security::e((string) $k['key_prefix']) ?>...</div>
                        </div>
                        <?php if ($k['revoked_at'] === null): ?>
                            <button type="button" class="revoke-key-btn text-rose-600 hover:underline" data-id="<?= (int) $k['id'] ?>"><?= t('Revoke') ?></button>
                        <?php else: ?>
                            <span class="from-badge bg-slate-100 text-slate-400 dark:bg-slate-800"><?= t('Revoked') ?></span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Multi-User Team & Custom CNAME (Premium) -->
<div class="grid gap-5 lg:grid-cols-2 mb-6">
    <div class="from-card p-5">
        <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold text-slate-900 dark:text-white"><?= t('Team members (multi-user)') ?></h3>
            <span class="from-badge <?= !empty($plan['team_members']) ? 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400' ?>">
                <?= !empty($plan['team_members']) ? 'Premium' : t('Premium only') ?>
            </span>
        </div>
        <form id="teamInviteForm" class="flex flex-wrap gap-2 mb-3 text-xs">
            <input type="email" name="email" placeholder="<?= Security::e(t('teammate@company.com')) ?>" class="from-input flex-1 min-w-[160px]" <?= empty($plan['team_members']) ? 'disabled' : '' ?>>
            <select name="role" class="from-input w-28" <?= empty($plan['team_members']) ? 'disabled' : '' ?>>
                <option value="viewer">Viewer</option>
                <option value="admin">Admin</option>
            </select>
            <button type="submit" class="from-btn-secondary text-xs" <?= empty($plan['team_members']) ? 'disabled' : '' ?>><?= t('Invite') ?></button>
        </form>
        <?php if ($teamMembers === []): ?>
            <p class="text-xs text-slate-400"><?= t('No additional team members yet.') ?></p>
        <?php else: ?>
            <div class="space-y-2 text-xs">
                <?php foreach ($teamMembers as $m): ?>
                    <div class="flex items-center justify-between rounded-lg border border-slate-100 px-3 py-2 dark:border-slate-800">
                        <div>
                            <div class="font-semibold text-slate-800 dark:text-slate-200"><?= Security::e((string) $m['invited_email']) ?></div>
                            <div class="text-[11px] text-slate-400"><?= t('Role') ?>: <?= Security::e((string) $m['role']) ?> &middot; <?= t('Status') ?>: <?= Security::e((string) $m['status']) ?></div>
                        </div>
                        <button type="button" class="revoke-member-btn text-rose-600 hover:underline" data-id="<?= (int) $m['id'] ?>"><?= t('Revoke') ?></button>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="from-card p-5">
        <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold text-slate-900 dark:text-white"><?= t('Custom collector CNAME / proxy') ?></h3>
            <span class="from-badge <?= !empty($plan['custom_cname']) ? 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400' ?>">
                <?= !empty($plan['custom_cname']) ? 'Premium' : t('Premium only') ?>
            </span>
        </div>
        <p class="text-xs text-slate-500 dark:text-slate-400 mb-3"><?= t('Use your own first-party domain (e.g.') ?> <code class="font-mono">analytics.yourdomain.com</code>) <?= t('to reduce script blocking.') ?></p>
        <form id="cnameForm" class="space-y-3 text-xs">
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('Choose domain') ?></label>
                <select name="site_id" class="from-input" <?= (empty($plan['custom_cname']) || $sites === []) ? 'disabled' : '' ?>>
                    <?php foreach ($sites as $s): ?>
                        <option value="<?= (int) $s['id'] ?>"><?= Security::e((string) $s['domain']) ?> <?= !empty($s['custom_collector_domain']) ? '(' . Security::e((string) $s['custom_collector_domain']) . ')' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('Custom CNAME domain') ?></label>
                <input type="text" name="custom_collector_domain" placeholder="<?= Security::e(t('analytics.yourdomain.com')) ?>" class="from-input font-mono" <?= empty($plan['custom_cname']) ? 'disabled' : '' ?>>
            </div>
            <button type="submit" class="from-btn-primary text-xs" <?= (empty($plan['custom_cname']) || $sites === []) ? 'disabled' : '' ?>><?= t('Save custom CNAME') ?></button>
        </form>
    </div>
</div>

<!-- Audit Log Trail -->
<div class="from-card p-5">
    <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3"><?= t('Account activity log') ?></h3>
    <?php if ($auditLogs === []): ?>
        <p class="text-xs text-slate-400"><?= t('No activity recorded yet.') ?></p>
    <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead>
                    <tr class="border-b border-slate-200 text-slate-500 dark:border-slate-800">
                        <th class="py-2 pr-3"><?= t('Time (UTC)') ?></th>
                        <th class="py-2 pr-3"><?= t('Action') ?></th>
                        <th class="py-2 pr-3">IP</th>
                        <th class="py-2"><?= t('Details') ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
                    <?php foreach ($auditLogs as $log): ?>
                        <tr>
                            <td class="py-2 pr-3 font-mono text-[11px] whitespace-nowrap"><?= Security::e((string) $log['created_at']) ?></td>
                            <td class="py-2 pr-3 font-semibold text-slate-800 dark:text-slate-200"><?= Security::e((string) $log['action']) ?></td>
                            <td class="py-2 pr-3 font-mono text-[11px] text-slate-400"><?= Security::e((string) ($log['ip_address'] ?? '-')) ?></td>
                            <td class="py-2 font-mono text-[11px] text-slate-500 break-all"><?= Security::e((string) ($log['meta_json'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<script>
(function () {
    var csrf = <?= json_encode($csrfToken) ?>;
    function postSettings(payload) {
        payload._csrf = csrf;
        return fetch('/api/settings.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify(payload)
        }).then(function (r) { return r.json(); });
    }
    function toast(msg, type) { if (window.FromApp) window.FromApp.toast(msg, type || 'success'); }

    var pForm = document.getElementById('profileForm');
    if (pForm) pForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(pForm);
        var selfEx = fd.get('self_excluded') === '1';
        document.cookie = selfEx ? 'from_ignore=1; path=/; max-age=31536000; SameSite=Lax' : 'from_ignore=; path=/; max-age=0';
        postSettings({
            action: 'update_profile',
            name: fd.get('name'),
            digest_frequency: fd.get('digest_frequency'),
            self_excluded: selfEx
        }).then(function (j) {
            if (j.ok) { toast('Profil & privasi disimpan.'); setTimeout(function () { location.reload(); }, 400); }
            else toast((j.error && j.error.message) || 'Gagal menyimpan profil.', 'error');
        });
    });

    var pwForm = document.getElementById('passwordForm');
    if (pwForm) pwForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(pwForm);
        postSettings({
            action: 'change_password',
            current_password: fd.get('current_password'),
            new_password: fd.get('new_password')
        }).then(function (j) {
            if (j.ok) { toast('Password berhasil diperbarui.'); pwForm.reset(); }
            else toast((j.error && j.error.message) || 'Gagal ganti password.', 'error');
        });
    });

    var whForm = document.getElementById('webhookForm');
    if (whForm) whForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(whForm);
        postSettings({
            action: 'update_webhook',
            webhook_url: fd.get('webhook_url'),
            webhook_secret: fd.get('webhook_secret')
        }).then(function (j) {
            if (j.ok) { toast('Webhook terenkripsi disimpan.'); whForm.reset(); }
            else toast((j.error && j.error.message) || 'Gagal menyimpan webhook.', 'error');
        });
    });

    var akForm = document.getElementById('apiKeyForm');
    if (akForm) akForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(akForm);
        postSettings({ action: 'create_api_key', name: fd.get('name') }).then(function (j) {
            if (j.ok) {
                document.getElementById('newApiKeyBanner').classList.remove('hidden');
                document.getElementById('newApiKeyVal').textContent = j.api_key.raw_key;
                toast('API Key baru dibuat.');
            } else toast((j.error && j.error.message) || 'Gagal membuat API key.', 'error');
        });
    });

    document.querySelectorAll('.revoke-key-btn').forEach(function (b) {
        b.addEventListener('click', function () {
            postSettings({ action: 'revoke_api_key', key_id: parseInt(b.getAttribute('data-id'), 10) }).then(function (j) {
                if (j.ok) { toast('API Key dicabut.'); location.reload(); }
                else toast((j.error && j.error.message) || 'Gagal mencabut.', 'error');
            });
        });
    });

    var tmForm = document.getElementById('teamInviteForm');
    if (tmForm) tmForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(tmForm);
        postSettings({ action: 'invite_team_member', email: fd.get('email'), role: fd.get('role') }).then(function (j) {
            if (j.ok) { toast('Undangan anggota tim dikirim.'); location.reload(); }
            else toast((j.error && j.error.message) || 'Gagal mengundang.', 'error');
        });
    });

    document.querySelectorAll('.revoke-member-btn').forEach(function (b) {
        b.addEventListener('click', function () {
            postSettings({ action: 'revoke_team_member', member_id: parseInt(b.getAttribute('data-id'), 10) }).then(function (j) {
                if (j.ok) { toast('Akses anggota tim dicabut.'); location.reload(); }
                else toast((j.error && j.error.message) || 'Gagal mencabut.', 'error');
            });
        });
    });

    var cnForm = document.getElementById('cnameForm');
    if (cnForm) cnForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(cnForm);
        postSettings({
            action: 'set_custom_cname',
            site_id: parseInt(fd.get('site_id'), 10),
            custom_collector_domain: (fd.get('custom_collector_domain') || '').toString().trim()
        }).then(function (j) {
            if (j.ok) { toast('Custom CNAME disimpan.'); }
            else toast((j.error && j.error.message) || 'Gagal menyimpan CNAME.', 'error');
        });
    });
})();
</script>

<?php
/** @var array<string, mixed> $security */
$security = $security ?? [];
$csrfSecurity = Security::csrfToken();
$securityNotices = [
    'verification_sent' => t('Verification link sent to your email.'),
    'verification_failed' => t('Verification could not be sent (the email may already be verified).'),
    'totp_setup' => t('2FA secret created. Open the link and enter the 6-digit code to enable it.'),
    'totp_enabled' => t('2FA was enabled.'),
    'totp_disabled' => t('2FA was disabled.'),
    'totp_invalid' => t('Invalid 2FA code.'),
    'totp_error' => t('2FA could not be enabled.'),
    'sessions_revoked' => t('All other sessions were revoked.'),
];
?>
<section class="mt-4 grid grid-cols-1 gap-3 lg:grid-cols-3">
    <div class="from-card p-4 lg:col-span-2">
        <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= t('Account security') ?></h2>
        <p class="mt-0.5 text-[10px] text-slate-400"><?= t('Email verification, two-factor authentication (TOTP), and session control') ?></p>

        <?php if (isset($securityNotices[$notice ?? ''])): ?>
            <div class="mt-3 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-[11px] text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-300">
                <?= Security::e($securityNotices[$notice]) ?>
            </div>
        <?php endif; ?>

        <div class="mt-3 space-y-3 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-slate-50 px-3 py-2.5 dark:bg-slate-800/50">
                <div>
                    <p class="font-semibold text-slate-700 dark:text-slate-200">Email <?= Security::e((string) $user['email']) ?></p>
                    <p class="text-[10px] text-slate-400">
                        <?= !empty($security['email_verified']) ? t('Verified') : t('Not verified') ?>
                        · <?= t('email transport:') ?> <?= Security::e((string) ($security['mail_transport'] ?? 'log')) ?>
                    </p>
                </div>
                <?php if (empty($security['email_verified'])): ?>
                    <form method="post" action="/app/settings">
                        <input type="hidden" name="_csrf" value="<?= Security::e($csrfSecurity) ?>">
                        <input type="hidden" name="action" value="request_verification">
                        <button type="submit" class="from-btn-secondary py-1.5 text-xs"><?= t('Send verification') ?></button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="rounded-lg bg-slate-50 px-3 py-2.5 dark:bg-slate-800/50">
                <p class="font-semibold text-slate-700 dark:text-slate-200">
                    2FA: <?= !empty($security['totp_enabled']) ? t('enabled') : t('not enabled') ?>
                </p>
                <?php if (empty($security['totp_enabled'])): ?>
                    <?php if (!empty($security['totp_setup']['secret'])): ?>
                        <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400"><?= t('Secret (enter it manually in your authenticator app):') ?></p>
                        <code class="mt-1 block break-all rounded bg-white px-2 py-1 font-mono text-[11px] text-slate-700 dark:bg-slate-900 dark:text-slate-200"><?= Security::e((string) $security['totp_setup']['secret']) ?></code>
                        <a href="<?= Security::e((string) $security['totp_setup']['uri']) ?>" class="mt-1 inline-block break-all text-[10px] text-emerald-600 hover:underline dark:text-emerald-400"><?= Security::e((string) $security['totp_setup']['uri']) ?></a>
                        <form method="post" action="/app/settings" class="mt-2 flex gap-2">
                            <input type="hidden" name="_csrf" value="<?= Security::e($csrfSecurity) ?>">
                            <input type="hidden" name="action" value="totp_confirm">
                            <input name="code" inputmode="numeric" maxlength="6" required placeholder="<?= Security::e(t('6-digit code')) ?>" class="from-input py-1.5 text-xs">
                            <button type="submit" class="from-btn-primary py-1.5 text-xs"><?= t('Enable') ?></button>
                        </form>
                    <?php else: ?>
                        <form method="post" action="/app/settings" class="mt-2">
                            <input type="hidden" name="_csrf" value="<?= Security::e($csrfSecurity) ?>">
                            <input type="hidden" name="action" value="totp_start">
                            <button type="submit" class="from-btn-secondary py-1.5 text-xs"><?= t('Enable 2FA') ?></button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <form method="post" action="/app/settings" class="mt-2 flex gap-2">
                        <input type="hidden" name="_csrf" value="<?= Security::e($csrfSecurity) ?>">
                        <input type="hidden" name="action" value="totp_disable">
                        <input name="code" inputmode="numeric" maxlength="6" required placeholder="<?= Security::e(t('6-digit code')) ?>" class="from-input py-1.5 text-xs">
                        <button type="submit" class="from-btn-secondary py-1.5 text-xs"><?= t('Disable 2FA') ?></button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-slate-50 px-3 py-2.5 dark:bg-slate-800/50">
                <div>
                    <p class="font-semibold text-slate-700 dark:text-slate-200"><?= t('Login sessions') ?></p>
                    <p class="text-[10px] text-slate-400"><?= t('Session epoch') ?> #<?= (int) ($security['session_epoch'] ?? 0) ?> · <?= t('role') ?> <?= Security::e((string) ($security['role'] ?? 'owner')) ?></p>
                </div>
                <form method="post" action="/app/settings" onsubmit="return confirm(<?= Security::e(json_encode(t('Revoke all other sessions? You will stay signed in on this device.'))) ?>);">
                    <input type="hidden" name="_csrf" value="<?= Security::e($csrfSecurity) ?>">
                    <input type="hidden" name="action" value="revoke_sessions">
                    <button type="submit" class="from-btn-secondary py-1.5 text-xs"><?= t('Revoke all other sessions') ?></button>
                </form>
            </div>
        </div>
    </div>

    <div class="from-card p-4">
        <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= t('Admin notes') ?></h2>
        <ul class="mt-2 space-y-1.5 text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
            <li><?= t('Email transport & SMTP are configured in') ?> <span class="font-mono">/admin/settings</span> <?= t('under the') ?> <em>Email</em> <?= t('group.') ?></li>
            <li><?= t('When') ?> <em><?= t('email verification required') ?></em> <?= t('is on, new accounts must click the link before signing in.') ?></li>
            <li><?= t('2FA uses standard TOTP (Google Authenticator, 1Password, Authy).') ?></li>
            <li><?= t('Revoking sessions bumps the epoch so other devices sign out automatically.') ?></li>
        </ul>
    </div>
</section>
