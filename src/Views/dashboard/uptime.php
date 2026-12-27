<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\UptimeService;

/** @var array<string, mixed> $user */
/** @var list<array<string, mixed>> $sites */
/** @var ?array<string, mixed> $activeSite */
/** @var array<string, mixed> $plan */

$csrfToken = Security::csrfToken();
$summary = $activeSite !== null ? UptimeService::getSiteUptimeSummary((int) $activeSite['id'], 30) : null;
$checksJson = json_encode($summary['checks'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$curStatus = (string) ($summary['current_status'] ?? 'unknown');
$statusBadge = match ($curStatus) {
    'up' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300',
    'degraded' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    'down' => 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300',
    default => 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
};
?>

<?php if ($activeSite === null || $summary === null): ?>
    <div class="from-card p-8 text-center text-sm text-slate-500"><?= t('Add a domain first from the Domains & Snippet page.') ?></div>
<?php else: ?>

<div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between mb-6">
    <div>
        <h2 class="text-lg font-bold text-slate-900 dark:text-white flex items-center gap-2">
            Uptime &amp; Latency Monitor — <?= Security::e((string) $activeSite['domain']) ?>
            <span class="from-badge <?= $statusBadge ?> uppercase"><?= Security::e($curStatus) ?></span>
        </h2>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            <?= t('Automation:') ?> <strong><?= !empty($plan['uptime_auto']) ? t('On (cron)') : t('Manual only (Free)') ?></strong> &middot;
            <?= t('Email alerts:') ?> <strong><?= !empty($plan['uptime_alerts']) ? t('On') : t('Not available on Free') ?></strong> &middot;
            <?= t('Webhook:') ?> <strong><?= !empty($plan['webhook_alerts']) ? t('On (Premium)') : t('Premium only') ?></strong>
        </p>
    </div>
    <button type="button" id="probeNowBtn" class="from-btn-primary text-xs shrink-0"
            data-site-id="<?= (int) $activeSite['id'] ?>" data-csrf="<?= Security::e($csrfToken) ?>">
        Probe Sekarang
    </button>
</div>

<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 mb-6">
    <div class="from-card p-5">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Uptime (30 days)') ?></div>
        <div class="mt-2 text-2xl font-bold text-emerald-600 dark:text-emerald-400 tabular-nums"><?= number_format((float) $summary['uptime_pct'], 2) ?>%</div>
        <div class="mt-1 text-[11px] text-slate-400"><?= (int) $summary['up_checks'] ?> / <?= (int) $summary['total_checks'] ?> <?= t('successful probes') ?></div>
    </div>
    <div class="from-card p-5">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Average latency') ?></div>
        <div class="mt-2 text-2xl font-bold text-slate-900 dark:text-white tabular-nums"><?= (int) $summary['avg_latency_ms'] ?> ms</div>
        <div class="mt-1 text-[11px] text-slate-400"><?= t('Max:') ?> <?= (int) $summary['max_latency_ms'] ?> ms</div>
    </div>
    <div class="from-card p-5">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Total failures (down)') ?></div>
        <div class="mt-2 text-2xl font-bold text-slate-900 dark:text-white tabular-nums"><?= (int) $summary['down_checks'] ?></div>
        <div class="mt-1 text-[11px] text-slate-400"><?= t('Open incidents:') ?> <?= $summary['open_incident'] !== null ? '1' : '0' ?></div>
    </div>
    <div class="from-card p-5">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Failure threshold') ?></div>
        <div class="mt-2 text-2xl font-bold text-slate-900 dark:text-white tabular-nums"><?= (int) ($activeSite['uptime_fail_threshold'] ?? 3) ?>x</div>
        <div class="mt-1 text-[11px] text-slate-400"><?= t('Alert cooldown: 30 minutes') ?></div>
    </div>
</div>

<div class="grid gap-5 lg:grid-cols-3 mb-6">
    <!-- Latency Chart -->
    <div class="from-card p-5 lg:col-span-2">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3"><?= t('Response latency history (ms)') ?></h3>
        <div id="latencyChart" class="w-full min-w-0 min-h-[180px]" data-empty="<?= Security::e(t('No uptime probe history yet.')) ?>"></div>
    </div>

    <!-- Probe Config -->
    <div class="from-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3"><?= t('Uptime probe configuration') ?></h3>
        <form id="uptimeConfigForm" class="space-y-3 text-xs" data-site-id="<?= (int) $activeSite['id'] ?>">
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('Probe target URL (HTTPS)') ?></label>
                <input type="url" name="uptime_url" value="<?= Security::e((string) ($activeSite['uptime_url'] ?? '')) ?>"
                       placeholder="https://<?= Security::e((string) $activeSite['domain']) ?>/"
                       class="from-input font-mono">
                <p class="mt-1 text-[11px] text-slate-400"><?= t('Leave empty to use https://domain/. Private IPs and localhost are blocked by the SSRF guard.') ?></p>
            </div>
            <div>
                <label class="mb-1 block font-medium text-slate-700 dark:text-slate-300"><?= t('Consecutive failure threshold (1–5)') ?></label>
                <input type="number" name="uptime_fail_threshold" min="1" max="5" value="<?= (int) ($activeSite['uptime_fail_threshold'] ?? 3) ?>" class="from-input">
            </div>
            <label class="flex items-center gap-2 text-slate-700 dark:text-slate-300">
                <input type="checkbox" name="uptime_enabled" value="1" <?= !empty($activeSite['uptime_enabled']) ? 'checked' : '' ?> class="rounded border-slate-300">
                Aktifkan pemantauan uptime berkala
            </label>
            <button type="submit" class="from-btn-secondary w-full text-xs"><?= t('Save uptime configuration') ?></button>
        </form>
    </div>
</div>

<!-- Incidents Table -->
<div class="from-card p-5">
    <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3"><?= t('Incident & recovery history') ?></h3>
    <?php if (empty($summary['incidents'])): ?>
        <p class="text-xs font-medium text-emerald-600 dark:text-emerald-400"><?= Security::e(t(Brand::MICROCOPY['healthy'])) ?></p>
        <p class="mt-1 text-xs text-slate-400"><?= t('No downtime incidents recorded in the last 30 days.') ?></p>
    <?php else: ?>
        <div class="overflow-x-auto">
            <div class="-mx-1 overflow-x-auto pb-1">
                <table class="w-full min-w-[26rem] text-left text-xs">
                <thead>
                    <tr class="border-b border-slate-200 text-slate-500 dark:border-slate-800">
                        <th class="py-2 pr-3"><?= t('Started (UTC)') ?></th>
                        <th class="py-2 pr-3"><?= t('Recovered (UTC)') ?></th>
                        <th class="py-2 pr-3"><?= t('Status') ?></th>
                        <th class="py-2 pr-3"><?= t('Reason') ?></th>
                        <th class="py-2 pr-3"><?= t('Last alert') ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
                    <?php foreach ($summary['incidents'] as $inc): ?>
                        <tr>
                            <td class="py-2 pr-3 font-mono text-[11px]"><?= Security::e((string) $inc['started_at']) ?></td>
                            <td class="py-2 pr-3 font-mono text-[11px]"><?= Security::e((string) ($inc['resolved_at'] ?? 'Masih berlangsung')) ?></td>
                            <td class="py-2 pr-3">
                                <span class="from-badge <?= (int) $inc['is_open'] === 1 ? 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' ?>">
                                    <?= (int) $inc['is_open'] === 1 ? 'OPEN' : 'RESOLVED' ?>
                                </span>
                            </td>
                            <td class="py-2 pr-3"><?= Security::e((string) ($inc['reason'] ?? '-')) ?></td>
                            <td class="py-2 pr-3 font-mono text-[11px]"><?= Security::e((string) ($inc['last_notified_at'] ?? '-')) ?></td>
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
    var checks = <?= $checksJson ?: '[]' ?>;
    if (window.FromCharts && document.getElementById('latencyChart')) {
        window.FromCharts.renderLatencyChart('latencyChart', checks);
    }
    var probeBtn = document.getElementById('probeNowBtn');
    if (probeBtn) {
        probeBtn.addEventListener('click', function () {
            var sid = parseInt(probeBtn.getAttribute('data-site-id'), 10);
            var csrf = probeBtn.getAttribute('data-csrf');
            probeBtn.disabled = true;
            probeBtn.textContent = 'Mem-probe...';
            fetch('/api/uptime.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ action: 'probe', site_id: sid, _csrf: csrf })
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (j.ok) {
                    var p = j.probe;
                    if (window.FromApp) window.FromApp.toast(<?= json_encode(t('Probe result: ')) ?> + p.status.toUpperCase() + ' (HTTP ' + p.http_code + ', ' + p.latency_ms + ' ms)', p.status === 'down' ? 'error' : 'success');
                    setTimeout(function () { window.location.reload(); }, 500);
                } else {
                    if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || 'Probe gagal.', 'error');
                    probeBtn.disabled = false;
                    probeBtn.textContent = 'Probe Sekarang';
                }
            });
        });
    }
    var cfgForm = document.getElementById('uptimeConfigForm');
    if (cfgForm) {
        cfgForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var fd = new FormData(cfgForm);
            var csrf = <?= json_encode($csrfToken) ?>;
            var payload = {
                action: 'configure',
                site_id: parseInt(cfgForm.getAttribute('data-site-id'), 10),
                uptime_url: (fd.get('uptime_url') || '').toString().trim(),
                uptime_fail_threshold: parseInt(fd.get('uptime_fail_threshold') || '3', 10),
                uptime_enabled: fd.get('uptime_enabled') === '1',
                _csrf: csrf
            };
            fetch('/api/uptime.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify(payload)
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (j.ok) {
                    if (window.FromApp) window.FromApp.toast('Konfigurasi uptime disimpan.', 'success');
                    setTimeout(function () { window.location.reload(); }, 400);
                } else {
                    if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || 'Gagal menyimpan.', 'error');
                }
            });
        });
    }
})();
</script>
<?php endif; ?>
