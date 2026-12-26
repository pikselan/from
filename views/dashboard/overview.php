<?php
use From\Analytics;
use From\Plans;
use From\Sites;
/** @var array $user */
$uid = (int) $user['id'];
$allSites = Sites::allForUser($uid);
$activeSites = array_values(array_filter($allSites, function ($s) { return (bool) $s['is_active']; }));
$selId = isset($_GET['site_id']) && (int) $_GET['site_id'] > 0 ? (int) $_GET['site_id'] : null;
$ids = Analytics::siteIdsForUser($uid, $selId);
$range = (string) ($_GET['range'] ?? '7d');
$tz = $activeSites ? (string) ($activeSites[0]['timezone'] ?? 'Asia/Jakarta') : 'Asia/Jakarta';
list($from, $to) = Analytics::range($range, $_GET['from'] ?? null, $_GET['to'] ?? null, $tz);
$sum = $ids ? Analytics::summary($ids, $from, $to) : ['pageviews' => 0, 'unique_visitors' => 0, 'sessions' => 0, 'bounces' => 0, 'total_duration_sec' => 0, 'bounce_rate' => 0, 'avg_duration_sec' => 0];
$rt = $ids ? Analytics::realtime($ids) : 0;
$series = $ids ? Analytics::timeseries($ids, $from, $to) : [];
$allowed = Plans::dimensions((string) $user['plan_code']);
$topPages = $ids ? Analytics::dimensions($ids, $from, $to, 'path', $allowed, 5) : [];
$maxPv = 1;
foreach ($series as $s) { $maxPv = max($maxPv, (int) $s['pageviews']); }
$ranges = ['today' => 'Hari ini', '7d' => '7 Hari', '30d' => '30 Hari'];
?>
<?php if (!empty($vars['not_found'])): ?>
    <div class="rounded-2xl border border-slate-200 bg-white p-10 text-center dark:border-slate-800 dark:bg-slate-900"><h2 class="text-xl font-bold">404 — Halaman tidak ditemukan</h2><a href="<?= e(from_url('dashboard')) ?>" class="mt-4 inline-block rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Ke Ringkasan</a></div>
<?php elseif (!$activeSites): ?>
    <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-12 text-center dark:border-slate-700 dark:bg-slate-900">
        <div class="text-5xl">📊</div>
        <h2 class="mt-4 text-xl font-extrabold">Mulai dengan satu domain</h2>
        <p class="mx-auto mt-2 max-w-md text-sm text-slate-500 dark:text-slate-400">Tambahkan domain di menu Domain, salin snippet &lt; 2 KB, lalu pasang di tag &lt;head&gt;. Data akan muncul setelah kunjungan pertama tercatat.</p>
        <a href="<?= e(from_url('domains')) ?>" class="mt-6 inline-block rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700">+ Tambah domain pertama</a>
    </div>
<?php else: ?>
<div class="space-y-6">
    <!-- Filter bar -->
    <div class="flex flex-wrap items-center gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <form method="get" class="flex flex-wrap items-center gap-2">
            <select name="site_id" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium outline-none dark:border-slate-700 dark:bg-slate-950">
                <option value="">Semua domain aktif</option>
                <?php foreach ($activeSites as $s): ?><option value="<?= (int) $s['id'] ?>" <?= $selId === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['domain']) ?></option><?php endforeach; ?>
            </select>
            <div class="flex rounded-lg border border-slate-200 p-0.5 dark:border-slate-700">
                <?php foreach ($ranges as $k => $label): ?>
                    <a href="<?= e(from_url('dashboard?' . http_build_query(['site_id' => $selId, 'range' => $k]))) ?>" class="rounded-md px-2.5 py-1 text-xs font-semibold transition <?= $range === $k ? 'bg-indigo-600 text-white' : 'text-slate-500 hover:text-slate-800 dark:hover:text-white' ?>"><?= e($label) ?></a>
                <?php endforeach; ?>
            </div>
            <button type="submit" class="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white dark:bg-indigo-600">Terapkan</button>
        </form>
        <span class="ml-auto text-xs text-slate-400"><?= e($from) ?> → <?= e($to) ?> · <?= e($tz) ?></span>
    </div>

    <!-- Metrik -->
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="flex items-center justify-between text-xs font-semibold text-slate-500 dark:text-slate-400"><span>Pengunjung aktif</span><span class="h-2 w-2 rounded-full bg-emerald-500"></span></div>
            <div class="mt-2 text-3xl font-extrabold tracking-tight"><?= number_format($rt) ?></div>
            <div class="mt-1 text-[11px] text-slate-400">Dalam 5 menit terakhir</div>
        </div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="text-xs font-semibold text-slate-500 dark:text-slate-400">Unique Visitors</div>
            <div class="mt-2 text-3xl font-extrabold tracking-tight"><?= number_format((int) $sum['unique_visitors']) ?></div>
            <div class="mt-1 text-[11px] text-slate-400">Hash harian, tanpa IP mentah</div>
        </div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="text-xs font-semibold text-slate-500 dark:text-slate-400">Total Pageviews</div>
            <div class="mt-2 text-3xl font-extrabold tracking-tight"><?= number_format((int) $sum['pageviews']) ?></div>
            <div class="mt-1 text-[11px] text-slate-400"><?= number_format((int) $sum['sessions']) ?> sesi</div>
        </div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="text-xs font-semibold text-slate-500 dark:text-slate-400">Bounce Rate · Avg Durasi</div>
            <div class="mt-2 text-3xl font-extrabold tracking-tight"><?= e(number_format((float) $sum['bounce_rate'], 1)) ?>%</div>
            <div class="mt-1 text-[11px] text-slate-400">Rata-rata aktif <?= gmdate('i:s', (int) $sum['avg_duration_sec']) ?></div>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
        <!-- Grafik -->
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900 lg:col-span-2">
            <div class="flex items-center justify-between"><h2 class="text-sm font-bold">Tren Pageviews</h2><span class="text-[11px] text-slate-400">Roll-up harian</span></div>
            <?php if (!$series): ?>
                <div class="mt-6 rounded-xl border border-dashed border-slate-200 p-10 text-center text-sm text-slate-400 dark:border-slate-800">Belum ada data pada rentang ini. Pastikan snippet terpasang dan cron rollup berjalan.</div>
            <?php else: ?>
                <svg viewBox="0 0 600 180" class="mt-5 w-full" role="img" aria-label="Grafik pageviews harian">
                    <?php
                    $n = count($series);
                    $slot = 600 / max(1, $n);
                    $bw = min(36, max(4, $slot * 0.62));
                    foreach ($series as $i => $row):
                        $h = max(2, round(((int) $row['pageviews'] / $maxPv) * 135));
                        $x = round($i * $slot + ($slot - $bw) / 2);
                        $y = 150 - $h;
                    ?>
                        <rect x="<?= $x ?>" y="<?= $y ?>" width="<?= round($bw) ?>" height="<?= $h ?>" rx="3" fill="#4f46e5" opacity="0.85"/>
                        <text x="<?= round($x + $bw / 2) ?>" y="170" text-anchor="middle" font-size="9" fill="#94a3b8"><?= e(substr((string) $row['stat_date'], 5)) ?></text>
                    <?php endforeach; ?>
                    <line x1="0" y1="150" x2="600" y2="150" stroke="#e2e8f0" stroke-width="1"/>
                </svg>
            <?php endif; ?>
        </section>

        <!-- Top pages -->
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="flex items-center justify-between"><h2 class="text-sm font-bold">Top Pages</h2><a href="<?= e(from_url('analytics')) ?>" class="text-xs font-semibold text-indigo-600 dark:text-indigo-400">Semua →</a></div>
            <?php if (!$topPages): ?>
                <p class="mt-6 text-center text-xs text-slate-400">Belum ada halaman tercatat.</p>
            <?php else: ?>
                <ul class="mt-4 divide-y divide-slate-100 text-xs dark:divide-slate-800">
                    <?php foreach ($topPages as $p): ?>
                        <li class="flex items-center justify-between gap-2 py-2.5"><span class="truncate font-medium" title="<?= e($p['dim_value']) ?>"><?= e($p['dim_value']) ?></span><span class="shrink-0 rounded-md bg-slate-100 px-2 py-0.5 font-semibold text-slate-600 dark:bg-slate-800 dark:text-slate-300"><?= number_format((int) $p['hits']) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <!-- Pintasan terpadu -->
    <div class="grid gap-4 sm:grid-cols-3">
        <a href="<?= e(from_url('audits')) ?>" class="rounded-2xl border border-slate-200 bg-white p-4 transition hover:border-indigo-300 dark:border-slate-800 dark:bg-slate-900"><div class="text-sm font-bold">🛡️ SEO & Security Audit</div><div class="mt-1 text-xs text-slate-500 dark:text-slate-400">Cek title, canonical, HSTS, CSP, TLS & skor A–F</div></a>
        <a href="<?= e(from_url('uptime')) ?>" class="rounded-2xl border border-slate-200 bg-white p-4 transition hover:border-indigo-300 dark:border-slate-800 dark:bg-slate-900"><div class="text-sm font-bold">⚡ Uptime & Latency</div><div class="mt-1 text-xs text-slate-500 dark:text-slate-400">Status HTTP, TTFB, insiden & alert</div></a>
        <a href="<?= e(from_url('domains')) ?>" class="rounded-2xl border border-slate-200 bg-white p-4 transition hover:border-indigo-300 dark:border-slate-800 dark:bg-slate-900"><div class="text-sm font-bold">🌐 Snippet & Self-Exclusion</div><div class="mt-1 text-xs text-slate-500 dark:text-slate-400">Kelola domain, tag pelacakan & share link</div></a>
    </div>
</div>
<?php endif; ?>
