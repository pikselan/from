<?php
use From\Analytics;
use From\Plans;
use From\Sites;
/** @var array $user */
$uid = (int) $user['id'];
$plan = $user['plan'];
$allowed = Plans::dimensions((string) $user['plan_code']);
$activeSites = array_values(array_filter(Sites::allForUser($uid), function ($s) { return (bool) $s['is_active']; }));
$selId = isset($_GET['site_id']) && (int) $_GET['site_id'] > 0 ? (int) $_GET['site_id'] : null;
$ids = Analytics::siteIdsForUser($uid, $selId);
$range = (string) ($_GET['range'] ?? '30d');
$tz = $activeSites ? (string) $activeSites[0]['timezone'] : 'Asia/Jakarta';
list($from, $to) = Analytics::range($range, $_GET['from'] ?? null, $_GET['to'] ?? null, $tz);
$dim = (string) ($_GET['dim'] ?? 'path');
if (!in_array($dim, $allowed, true)) $dim = 'path';
$rows = $ids ? Analytics::dimensions($ids, $from, $to, $dim, $allowed, 25) : [];
$sum = $ids ? Analytics::summary($ids, $from, $to) : ['pageviews' => 0, 'unique_visitors' => 0, 'sessions' => 0, 'bounce_rate' => 0, 'avg_duration_sec' => 0];
$maxHits = 1;
foreach ($rows as $r) $maxHits = max($maxHits, (int) $r['hits']);
$dimLabels = [
    'path' => 'Halaman', 'referrer' => 'Referrer', 'country' => 'Negara', 'city' => 'Kota',
    'device' => 'Perangkat', 'os' => 'Sistem Operasi', 'browser' => 'Browser',
    'utm_source' => 'UTM Source', 'utm_medium' => 'UTM Medium', 'utm_campaign' => 'UTM Campaign', 'event' => 'Custom Events',
];
$exportQs = http_build_query(['site_id' => $selId, 'range' => $range, 'from' => $from, 'to' => $to, 'dim' => $dim, 'mode' => 'dimension']);
$dailyQs = http_build_query(['site_id' => $selId, 'range' => $range, 'from' => $from, 'to' => $to, 'mode' => 'daily']);
$shares = Sites::shareLinks($uid);
?>
<?php if (!$activeSites): ?>
    <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center dark:border-slate-700 dark:bg-slate-900">
        <p class="text-sm text-slate-500">Tambahkan domain aktif terlebih dahulu untuk melihat analitik.</p>
        <a href="<?= e(from_url('domains')) ?>" class="mt-4 inline-block rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Kelola Domain</a>
    </div>
<?php else: ?>
<div class="space-y-6">
    <!-- Filter & export -->
    <div class="flex flex-wrap items-center gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <form method="get" class="flex flex-wrap items-center gap-2">
            <select name="site_id" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs dark:border-slate-700 dark:bg-slate-950">
                <option value="">Semua domain</option>
                <?php foreach ($activeSites as $s): ?><option value="<?= (int) $s['id'] ?>" <?= $selId === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['domain']) ?></option><?php endforeach; ?>
            </select>
            <select name="range" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs dark:border-slate-700 dark:bg-slate-950">
                <?php foreach (['today' => 'Hari ini', '7d' => '7 Hari', '30d' => '30 Hari', 'custom' => 'Custom'] as $k => $v): ?><option value="<?= e($k) ?>" <?= $range === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?>
            </select>
            <?php if ($range === 'custom'): ?>
                <input type="date" name="from" value="<?= e($from) ?>" class="rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-xs dark:border-slate-700 dark:bg-slate-950">
                <span class="text-xs text-slate-400">–</span>
                <input type="date" name="to" value="<?= e($to) ?>" class="rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-xs dark:border-slate-700 dark:bg-slate-950">
            <?php endif; ?>
            <button type="submit" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white">Filter</button>
        </form>
        <div class="ml-auto flex gap-2">
            <?php if (Plans::allows((string) $user['plan_code'], 'export_csv')): ?>
                <a href="<?= e(from_url('api/export.php?' . $exportQs)) ?>" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800">↓ CSV</a>
            <?php else: ?><span class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs text-slate-400 dark:border-slate-700" title="Tersedia di Starter">↓ CSV (Starter)</span><?php endif; ?>
            <?php if (Plans::allows((string) $user['plan_code'], 'export_xlsx')): ?>
                <a href="<?= e(from_url('api/export.php?format=xlsx&' . $exportQs)) ?>" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">↓ XLSX</a>
            <?php endif; ?>
        </div>
    </div>

    <!-- Ringkasan -->
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">Pageviews</div><div class="mt-1 text-xl font-extrabold"><?= number_format((int) $sum['pageviews']) ?></div></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">Unique Visitors</div><div class="mt-1 text-xl font-extrabold"><?= number_format((int) $sum['unique_visitors']) ?></div></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">Bounce Rate</div><div class="mt-1 text-xl font-extrabold"><?= e(number_format((float) $sum['bounce_rate'], 1)) ?>%</div></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">Avg Durasi</div><div class="mt-1 text-xl font-extrabold"><?= e(gmdate('i:s', (int) $sum['avg_duration_sec'])) ?></div></div>
    </div>

    <!-- Dimensi -->
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap gap-1.5 border-b border-slate-100 pb-3 dark:border-slate-800">
            <?php foreach ($allowed as $d): if (!isset($dimLabels[$d])) continue; ?>
                <a href="<?= e(from_url('analytics?' . http_build_query(['site_id' => $selId, 'range' => $range, 'from' => $from, 'to' => $to, 'dim' => $d]))) ?>"
                   class="rounded-lg px-3 py-1.5 text-xs font-semibold transition <?= $dim === $d ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-300' ?>"><?= e($dimLabels[$d]) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="mt-4 flex items-center justify-between"><h2 class="text-sm font-bold"><?= e($dimLabels[$dim] ?? $dim) ?></h2><span class="text-[11px] text-slate-400"><?= count($rows) ?> entri · <?= e($from) ?> s/d <?= e($to) ?></span></div>
        <?php if (!$rows): ?>
            <div class="mt-6 rounded-xl border border-dashed border-slate-200 p-10 text-center text-sm text-slate-400 dark:border-slate-800">Belum ada data untuk dimensi ini pada rentang tanggal dipilih.</div>
        <?php else: ?>
            <div class="mt-4 space-y-2.5">
                <?php foreach ($rows as $r): $w = max(2, (int) round((int) $r['hits'] / $maxHits * 100)); ?>
                    <div>
                        <div class="flex items-center justify-between text-xs"><span class="truncate font-medium" title="<?= e($r['dim_value']) ?>"><?= e($r['dim_value']) ?></span><span class="ml-3 shrink-0 text-slate-500 dark:text-slate-400"><strong><?= number_format((int) $r['hits']) ?></strong> hits · <?= number_format((int) $r['unique_visitors']) ?> unik</span></div>
                        <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-full rounded-full bg-indigo-500 <?= $w >= 80 ? 'w-4/5' : ($w >= 60 ? 'w-3/5' : ($w >= 40 ? 'w-2/5' : ($w >= 20 ? 'w-1/5' : 'w-1/12'))) ?>"></div></div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div class="mt-5 border-t border-slate-100 pt-3 text-[11px] text-slate-400 dark:border-slate-800">Export harian: <a class="font-semibold text-indigo-600 dark:text-indigo-400" href="<?= e(from_url('api/export.php?' . $dailyQs)) ?>">CSV</a><?php if (Plans::allows((string) $user['plan_code'], 'export_xlsx')): ?> · <a class="font-semibold text-indigo-600 dark:text-indigo-400" href="<?= e(from_url('api/export.php?format=xlsx&' . $dailyQs)) ?>">XLSX</a><?php endif; ?></div>
    </section>

    <!-- Share link info -->
    <?php if ((int) $plan['share_links'] > 0): ?>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h2 class="text-sm font-bold">Share link read-only</h2>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Bagikan laporan tanpa akses ke pengaturan. <?= Plans::allows((string) $user['plan_code'], 'watermark') ? 'Tampil dengan watermark.' : '' ?></p>
            <?php if ($shares): ?>
                <div class="mt-3 flex flex-wrap gap-2">
                    <?php foreach ($shares as $sh): ?><button type="button" data-copy="<?= e(from_url('share/' . $sh['token'])) ?>" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800"><?= e($sh['label']) ?> · Salin URL</button><?php endforeach; ?>
                </div>
            <?php else: ?><p class="mt-2 text-xs text-slate-400">Belum ada share link. Buat di halaman <a class="text-indigo-600" href="<?= e(from_url('domains')) ?>">Domain</a>.</p><?php endif; ?>
        </section>
    <?php endif; ?>
</div>
<?php endif; ?>
