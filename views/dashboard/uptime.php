<?php
use From\Analytics;
use From\Database;
use From\Sites;
use From\Uptime;
/** @var array $user */
$uid = (int) $user['id'];
$plan = $user['plan'];
$activeSites = array_values(array_filter(Sites::allForUser($uid), function ($s) { return (bool) $s['is_active']; }));
$selId = isset($_GET['site_id']) && (int) $_GET['site_id'] > 0 ? (int) $_GET['site_id'] : ($activeSites ? (int) $activeSites[0]['id'] : 0);
$ids = $selId ? [$selId] : Analytics::siteIdsForUser($uid);
$checks = $ids ? Database::all('SELECT uc.*, s.domain FROM uptime_checks uc JOIN sites s ON s.id=uc.site_id WHERE uc.site_id = ? ORDER BY uc.checked_at DESC LIMIT 40', [$selId]) : [];
$incidents = $ids ? Database::all('SELECT ui.*, s.domain FROM uptime_incidents ui JOIN sites s ON s.id=ui.site_id WHERE ui.site_id = ? ORDER BY ui.started_at DESC LIMIT 15', [$selId]) : [];
$uptime30 = $selId ? Uptime::uptimePercent($selId, 30) : 100.0;
$avgLatency = 0;
if ($checks) { foreach ($checks as $c) $avgLatency += (int) $c['latency_ms']; $avgLatency = (int) round($avgLatency / count($checks)); }
$latest = $checks[0] ?? null;
$series = array_reverse($checks);
$maxLat = 1;
foreach ($series as $c) $maxLat = max($maxLat, (int) $c['latency_ms']);
$webhookSet = !empty($user['webhook_url_enc']);
$statusColor = ['up' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300', 'degraded' => 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300', 'down' => 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300'];
?>
<div class="space-y-6">
    <?php if (!$activeSites): ?>
        <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center dark:border-slate-700 dark:bg-slate-900"><p class="text-sm text-slate-500">Tambahkan domain aktif untuk monitoring uptime.</p><a href="<?= e(from_url('domains')) ?>" class="mt-4 inline-block rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Kelola Domain</a></div>
    <?php else: ?>
    <div class="flex flex-wrap items-center gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <form method="get"><select name="site_id" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs dark:border-slate-700 dark:bg-slate-950">
            <?php foreach ($activeSites as $s): ?><option value="<?= (int) $s['id'] ?>" <?= $selId === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['domain']) ?></option><?php endforeach; ?>
        </select><button type="submit" class="ml-2 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white dark:bg-indigo-600">Pilih</button></form>
        <span class="ml-auto text-xs text-slate-400">Interval: <?= (int) $plan['uptime_interval'] > 0 ? (int) $plan['uptime_interval'] . ' menit' : 'Tidak ada probe otomatis (Free)' ?> · Threshold <?= (int) from_config()['uptime_fail_threshold'] ?> kegagalan → DOWN</span>
    </div>

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <div class="text-xs font-semibold text-slate-400">Status Terkini</div>
            <div class="mt-2"><?php if ($latest): ?><span class="rounded-full px-3 py-1 text-xs font-bold uppercase <?= e($statusColor[$latest['status']] ?? '') ?>"><?= e($latest['status']) ?></span><div class="mt-2 text-[11px] text-slate-400">HTTP <?= e($latest['http_code'] ?: '—') ?> · <?= e($latest['checked_at']) ?> UTC</div><?php else: ?><span class="text-sm text-slate-400">Belum ada probe</span><?php endif; ?></div>
        </div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"><div class="text-xs font-semibold text-slate-400">Uptime 30 Hari</div><div class="mt-2 text-3xl font-extrabold tracking-tight"><?= e(number_format($uptime30, 2)) ?>%</div><div class="mt-1 text-[11px] text-slate-400"><?= count($incidents) ?> insiden tercatat</div></div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"><div class="text-xs font-semibold text-slate-400">Rata-rata Latensi (40 probe)</div><div class="mt-2 text-3xl font-extrabold tracking-tight"><?= number_format($avgLatency) ?><span class="text-sm font-medium text-slate-400"> ms</span></div><div class="mt-1 text-[11px] text-slate-400">Degraded &gt; <?= (int) from_config()['uptime_degraded_ms'] ?> ms</div></div>
    </div>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-bold">Latensi TTFB (probe terbaru)</h2>
        <?php if (!$series): ?><p class="mt-5 text-center text-xs text-slate-400">Belum ada data. Probe berjalan otomatis lewat cron setiap <?= (int) $plan['uptime_interval'] ?: 15 ?> menit untuk paket berbayar.</p><?php else: ?>
            <svg viewBox="0 0 600 150" class="mt-4 w-full" role="img" aria-label="Grafik latensi">
                <?php $n = count($series); $slot = 600 / max(1, $n);
                foreach ($series as $i => $c):
                    $h = max(2, round(((int) $c['latency_ms'] / $maxLat) * 115));
                    $x = round($i * $slot); $w = max(2, round($slot * 0.8));
                    $fill = $c['status'] === 'down' ? '#f43f5e' : ($c['status'] === 'degraded' ? '#f59e0b' : '#6366f1');
                ?>
                    <rect x="<?= $x ?>" y="<?= 130 - $h ?>" width="<?= $w ?>" height="<?= $h ?>" rx="2" fill="<?= $fill ?>" opacity="0.85"/>
                <?php endforeach; ?>
                <line x1="0" y1="130" x2="600" y2="130" stroke="#e2e8f0" stroke-width="1"/>
            </svg>
        <?php endif; ?>
    </section>

    <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h2 class="text-sm font-bold">Insiden</h2>
            <?php if (!$incidents): ?><p class="mt-4 text-xs text-emerald-600">✓ Tidak ada insiden tercatat.</p><?php else: ?>
                <ul class="mt-3 divide-y divide-slate-100 text-xs dark:divide-slate-800">
                    <?php foreach ($incidents as $in): ?><li class="flex items-start justify-between gap-3 py-2.5"><div><div class="font-semibold <?= $in['resolved_at'] ? 'text-emerald-600' : 'text-rose-600' ?>"><?= $in['resolved_at'] ? 'Pulih' : 'Berlangsung' ?></div><div class="text-slate-400"><?= e($in['started_at']) ?> UTC · <?= e($in['reason']) ?></div></div><span class="shrink-0 text-slate-400"><?= (int) $in['consecutive_fails'] ?>x gagal</span></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h2 class="text-sm font-bold">Kanal Alert</h2>
            <p class="mt-1 text-xs text-slate-500">Cooldown <?= (int) from_config()['alert_cooldown_min'] ?> menit (anti-spam). Webhook dienkripsi AES-256-GCM & tunduk SSRF guard.</p>
            <form method="post" class="mt-4 space-y-3">
                <?= csrf_field() ?><input type="hidden" name="action" value="save_alert_settings"><input type="hidden" name="_back" value="uptime">
                <div><label for="webhook_url" class="mb-1 block text-xs font-medium">Webhook URL (Premium)</label>
                    <input id="webhook_url" name="webhook_url" type="url" placeholder="<?= $webhookSet ? 'Tersimpan terenkripsi • isi untuk mengganti' : 'https://hooks.domain-anda.com/from' ?>" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs dark:border-slate-700 dark:bg-slate-950"></div>
                <div><label for="digest_frequency" class="mb-1 block text-xs font-medium">Digest Email</label>
                    <select id="digest_frequency" name="digest_frequency" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs dark:border-slate-700 dark:bg-slate-950">
                        <?php foreach (['none' => 'Nonaktif', 'weekly' => 'Mingguan', 'daily' => 'Harian (Premium)'] as $k => $v): ?><option value="<?= e($k) ?>" <?= ($user['digest_frequency'] ?? 'none') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?>
                    </select></div>
                <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700">Simpan pengaturan alert</button>
            </form>
            <?php if (!$plan['uptime_alerts']): ?><p class="mt-3 text-[11px] text-amber-600">Alert otomatis tersedia mulai paket Starter.</p><?php endif; ?>
        </section>
    </div>
    <?php endif; ?>
</div>
