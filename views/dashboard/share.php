<?php
/** @var array $share @var bool $watermark */
$sid = (int) $share['site_id'];
$tz = (string) ($share['timezone'] ?? 'Asia/Jakarta');
$range = (string) ($_GET['range'] ?? '30d');
list($from, $to) = \From\Analytics::range($range, $_GET['from'] ?? null, $_GET['to'] ?? null, $tz);
$sum = \From\Analytics::summary([$sid], $from, $to);
$series = \From\Analytics::timeseries([$sid], $from, $to);
$allowed = \From\Plans::dimensions((string) $share['plan_code']);
$topPages = \From\Analytics::dimensions([$sid], $from, $to, 'path', $allowed, 10);
$maxPv = 1;
foreach ($series as $s) $maxPv = max($maxPv, (int) $s['pageviews']);
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Laporan <?= e($share['domain']) ?> — From</title><link rel="stylesheet" href="<?= e(from_url('assets/app.css')) ?>"><script src="<?= e(from_url('assets/app.js')) ?>"></script></head>
<body class="min-h-screen bg-slate-50 p-4 text-slate-900 antialiased dark:bg-slate-950 dark:text-slate-100 sm:p-8">
<div class="mx-auto max-w-4xl space-y-5">
    <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <div class="flex items-center justify-between"><div class="flex items-center gap-2 font-extrabold"><span class="flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-600 text-white">F</span> From · <span class="text-sm font-medium text-slate-400">Read-only</span></div><button type="button" data-theme-toggle class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs dark:border-slate-700">◐ Tema</button></div>
        <h1 class="mt-5 text-2xl font-extrabold tracking-tight"><?= e($share['domain']) ?></h1>
        <p class="mt-1 text-sm text-slate-500"><?= e($share['label']) ?> · <?= e($from) ?> s/d <?= e($to) ?> (<?= e($tz) ?>)</p>
        <div class="mt-4 flex gap-2">
            <?php foreach (['7d' => '7 Hari', '30d' => '30 Hari'] as $k => $v): ?><a href="<?= e(from_url('share/' . $share['token'] . '?range=' . $k)) ?>" class="rounded-lg px-3 py-1 text-xs font-semibold <?= $range === $k ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300' ?>"><?= e($v) ?></a><?php endforeach; ?>
        </div>
    </div>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">Pageviews</div><div class="mt-1 text-xl font-extrabold"><?= number_format((int) $sum['pageviews']) ?></div></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">Unique Visitors</div><div class="mt-1 text-xl font-extrabold"><?= number_format((int) $sum['unique_visitors']) ?></div></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">Bounce Rate</div><div class="mt-1 text-xl font-extrabold"><?= e(number_format((float) $sum['bounce_rate'], 1)) ?>%</div></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">Avg Durasi</div><div class="mt-1 text-xl font-extrabold"><?= e(gmdate('i:s', (int) $sum['avg_duration_sec'])) ?></div></div>
    </div>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-bold">Tren Pageviews</h2>
        <?php if ($series): ?>
            <svg viewBox="0 0 600 150" class="mt-4 w-full" role="img" aria-label="Tren pageviews">
                <?php $n = count($series); $slot = 600 / max(1, $n); $bw = min(30, max(4, $slot * 0.6));
                foreach ($series as $i => $row): $h = max(2, round((int) $row['pageviews'] / $maxPv * 120)); $x = round($i * $slot + ($slot - $bw) / 2); ?>
                    <rect x="<?= $x ?>" y="<?= 130 - $h ?>" width="<?= round($bw) ?>" height="<?= $h ?>" rx="3" fill="#6366f1" opacity="0.85"/>
                    <text x="<?= round($x + $bw / 2) ?>" y="145" text-anchor="middle" font-size="8" fill="#94a3b8"><?= e(substr((string) $row['stat_date'], 5)) ?></text>
                <?php endforeach; ?>
            </svg>
        <?php else: ?><p class="mt-4 text-xs text-slate-400">Belum ada data.</p><?php endif; ?>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-bold">Top Pages</h2>
        <?php if ($topPages): ?>
            <ul class="mt-3 divide-y divide-slate-100 text-xs dark:divide-slate-800">
                <?php foreach ($topPages as $p): ?><li class="flex justify-between py-2"><span class="truncate"><?= e($p['dim_value']) ?></span><span class="font-semibold"><?= number_format((int) $p['hits']) ?></span></li><?php endforeach; ?>
            </ul>
        <?php else: ?><p class="mt-3 text-xs text-slate-400">Belum ada data halaman.</p><?php endif; ?>
    </section>

    <?php if ($watermark): ?>
        <div class="rounded-xl border border-dashed border-indigo-300 bg-indigo-50/60 p-3 text-center text-[11px] font-semibold text-indigo-600 dark:border-indigo-900 dark:bg-indigo-500/10 dark:text-indigo-300">Dibagikan melalui From · Laporan read-only berwatermark</div>
    <?php else: ?>
        <div class="text-center text-[11px] text-slate-400">Dibagikan melalui From</div>
    <?php endif; ?>
</div>
</body></html>
