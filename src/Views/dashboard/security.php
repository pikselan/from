<?php

declare(strict_types=1);

use From\Core\Security;
use From\Services\SecurityAuditService;

/** @var array<string, mixed> $user */
/** @var list<array<string, mixed>> $sites */
/** @var ?array<string, mixed> $activeSite */
/** @var array<string, mixed> $plan */

$csrfToken = Security::csrfToken();
$history = $activeSite !== null ? SecurityAuditService::getHistory((int) $activeSite['id'], 15) : [];
$latest = $history[0] ?? null;
$headersFound = $latest !== null && !empty($latest['headers_json']) ? (json_decode((string) $latest['headers_json'], true) ?: []) : [];
$recs = $latest !== null && !empty($latest['recommendations_json']) ? (json_decode((string) $latest['recommendations_json'], true) ?: []) : [];

$grade = $latest !== null ? (string) $latest['grade'] : '-';
$gradeColor = match ($grade) {
    'A' => 'bg-emerald-500 text-white dark:bg-emerald-400 dark:text-slate-950',
    'B' => 'bg-teal-500 text-white',
    'C' => 'bg-amber-500 text-white',
    'D' => 'bg-orange-500 text-white',
    'F' => 'bg-rose-600 text-white',
    default => 'bg-slate-200 text-slate-600',
};

$expectedHeaders = [
    'strict-transport-security' => 'Strict-Transport-Security (HSTS)',
    'content-security-policy' => 'Content-Security-Policy (CSP)',
    'x-frame-options' => 'X-Frame-Options',
    'x-content-type-options' => 'X-Content-Type-Options',
    'referrer-policy' => 'Referrer-Policy',
    'permissions-policy' => 'Permissions-Policy',
];
?>

<?php if ($activeSite === null): ?>
    <div class="from-card p-8 text-center text-sm text-slate-500"><?= t('Add a domain first from the Domains & Snippet page.') ?></div>
<?php else: ?>

<div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between mb-6">
    <div>
        <h2 class="text-lg font-bold text-slate-900 dark:text-white">Security Header & TLS Hygiene — <?= Security::e((string) $activeSite['domain']) ?></h2>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            <?= t('Evaluates HSTS, CSP, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, Permissions-Policy, the HTTPS redirect, and SSL/TLS expiry.') ?>
        </p>
    </div>
    <button type="button" id="runSecAuditBtn" class="from-btn-primary text-xs shrink-0"
            data-site-id="<?= (int) $activeSite['id'] ?>" data-csrf="<?= Security::e($csrfToken) ?>">
        Jalankan Audit Security &amp; TLS
    </button>
</div>

<?php if ($latest === null): ?>
    <div class="from-card p-8 text-center space-y-2">
        <p class="text-sm text-slate-500 dark:text-slate-400"><?= t('No security audit results for this domain yet.') ?></p>
        <p class="text-xs text-slate-400"><?= t('Run a scan to check security headers, the HTTP→HTTPS redirect, and the TLS certificate.') ?></p>
    </div>
<?php else: ?>

<div class="grid gap-5 lg:grid-cols-3 mb-6">
    <!-- Grade Card -->
    <div class="from-card p-6 flex flex-col items-center justify-center text-center">
        <div class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= t('Security grade') ?></div>
        <div class="mt-3 flex h-20 w-20 items-center justify-center rounded-2xl text-4xl font-black shadow-sm <?= $gradeColor ?>">
            <?= Security::e($grade) ?>
        </div>
        <div class="mt-3 text-sm font-bold text-slate-900 dark:text-white tabular-nums"><?= t('Score') ?> <?= (int) $latest['score'] ?>/100</div>
        <div class="mt-1 text-xs text-slate-400"><?= t('Checked') ?> <?= Security::e((string) $latest['checked_at']) ?> UTC</div>
    </div>

    <!-- Headers & TLS Checklist -->
    <div class="from-card p-6 lg:col-span-2 space-y-4">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white"><?= t('Header & TLS checks') ?></h3>
        <div class="grid gap-2.5 sm:grid-cols-2 text-xs">
            <?php foreach ($expectedHeaders as $hKey => $hLabel): ?>
                <?php $val = $headersFound[$hKey] ?? null; ?>
                <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold text-slate-800 dark:text-slate-200"><?= Security::e($hLabel) ?></span>
                        <span class="from-badge <?= $val !== null ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300' ?>">
                            <?= $val !== null ? t('Present') : t('Missing') ?>
                        </span>
                    </div>
                    <div class="mt-1 font-mono text-[11px] text-slate-400 truncate" title="<?= Security::e((string) ($val ?? '')) ?>">
                        <?= $val !== null ? Security::e((string) $val) : t('Header not sent by the server') ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800 flex items-center justify-between">
                <span class="font-semibold text-slate-800 dark:text-slate-200">HTTP &rarr; HTTPS Redirect</span>
                <span class="from-badge <?= (int) $latest['https_redirect'] === 1 ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' ?>">
                    <?= (int) $latest['https_redirect'] === 1 ? t('On') : t('Not yet') ?>
                </span>
            </div>
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800 flex items-center justify-between">
                <span class="font-semibold text-slate-800 dark:text-slate-200">Masa Berlaku SSL/TLS</span>
                <span class="from-badge bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300 font-mono">
                    <?= Security::e((string) ($latest['ssl_expires_at'] ?? t('Unreadable'))) ?>
                </span>
            </div>
        </div>
    </div>
</div>

<!-- Actionable Recommendations -->
<div class="from-card p-5 mb-6">
    <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-4"><?= t('Security improvement recommendations') ?></h3>
    <?php if ($recs === []): ?>
        <div class="py-6 text-center text-xs text-emerald-600 dark:text-emerald-400"><?= t('Header and TLS configuration look great. No critical recommendations!') ?></div>
    <?php else: ?>
        <div class="space-y-3">
            <?php foreach ($recs as $r): ?>
                <div class="rounded-xl border border-slate-200/80 p-3.5 dark:border-slate-800 text-xs">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold text-slate-900 dark:text-white"><?= Security::e((string) ($r['title'] ?? $r['header'] ?? '')) ?></span>
                        <span class="from-badge bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300 uppercase"><?= Security::e((string) ($r['severity'] ?? 'info')) ?></span>
                    </div>
                    <p class="mt-1 text-slate-500 dark:text-slate-400"><?= Security::e((string) ($r['recommendation'] ?? '')) ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php endif; ?>

<!-- Audit History -->
<div class="from-card p-5">
    <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3"><?= t('Security & TLS audit history') ?></h3>
    <?php if ($history === []): ?>
        <p class="text-xs text-slate-400"><?= t('No history stored yet.') ?></p>
    <?php else: ?>
        <div class="overflow-x-auto">
            <div class="-mx-1 overflow-x-auto pb-1">
                <table class="w-full min-w-[26rem] text-left text-xs">
                <thead>
                    <tr class="border-b border-slate-200 text-slate-500 dark:border-slate-800">
                        <th class="py-2 pr-3"><?= t('Time (UTC)') ?></th>
                        <th class="py-2 pr-3">Grade</th>
                        <th class="py-2 pr-3">Skor</th>
                        <th class="py-2 pr-3">HTTPS Redirect</th>
                        <th class="py-2 pr-3"><?= t('SSL expiry') ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
                    <?php foreach ($history as $h): ?>
                        <tr>
                            <td class="py-2 pr-3 font-mono text-[11px]"><?= Security::e((string) $h['checked_at']) ?></td>
                            <td class="py-2 pr-3 font-bold"><?= Security::e((string) $h['grade']) ?></td>
                            <td class="py-2 pr-3 tabular-nums"><?= (int) $h['score'] ?>/100</td>
                            <td class="py-2 pr-3"><?= (int) $h['https_redirect'] === 1 ? 'Ya' : 'Tidak' ?></td>
                            <td class="py-2 pr-3 font-mono text-[11px]"><?= Security::e((string) ($h['ssl_expires_at'] ?? '-')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
(function () {
    var btn = document.getElementById('runSecAuditBtn');
    if (!btn) return;
    btn.addEventListener('click', function () {
        var sid = parseInt(btn.getAttribute('data-site-id'), 10);
        var csrf = btn.getAttribute('data-csrf');
        btn.disabled = true;
        btn.textContent = 'Mengaudit Header & TLS...';
        fetch('/api/audit-run.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ site_id: sid, type: 'security', _csrf: csrf })
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (j.ok) {
                if (window.FromApp) window.FromApp.toast(<?= json_encode(t('Security audit finished — Grade ')) ?> + j.audit.grade + ' (' + j.audit.score + '/100).', 'success');
                setTimeout(function () { window.location.reload(); }, 500);
            } else {
                if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || <?= json_encode(t('Audit failed.')) ?>, 'error');
                btn.disabled = false;
                btn.textContent = 'Jalankan Audit Security & TLS';
            }
        });
    });
})();
</script>
<?php endif; ?>
