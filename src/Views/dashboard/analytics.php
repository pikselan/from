<?php

declare(strict_types=1);

use From\Core\Database;
use From\Core\Brand;
use From\Core\Security;
use From\Services\AnalyticsService;
use From\Services\SiteService;

/** @var array<string, mixed> $user */
/** @var list<array<string, mixed>> $sites */
/** @var ?array<string, mixed> $activeSite */
/** @var array<string, mixed> $plan */
/** @var array<string, mixed> $subscription */
/** @var array<string, mixed> $usage */

$csrfToken = Security::csrfToken();
$appUrl = rtrim((string) \From\Core\Config::get('app.url', ''), '/');
$rangeParam = (string) ($_GET['range'] ?? '7d');
$fromParam = isset($_GET['from']) ? (string) $_GET['from'] : null;
$toParam = isset($_GET['to']) ? (string) $_GET['to'] : null;

$analytics = $activeSite !== null
    ? AnalyticsService::getSiteAnalytics($activeSite, $plan, $rangeParam, $fromParam, $toParam)
    : null;

$kpis = $analytics['kpis'] ?? ['unique_visitors' => 0, 'pageviews' => 0, 'sessions' => 0, 'bounce_rate' => 0.0, 'avg_duration_sec' => 0];
$realtime = $analytics['realtime'] ?? ['active_visitors' => 0, 'active_pageviews_5m' => 0, 'window_minutes' => 5];
$trend = $analytics['trend'] ?? [];
$dims = $analytics['dimensions'] ?? [];
$gates = $analytics['plan_gates'] ?? [];

$quotaLimit = (int) ($usage['quota_limit'] ?? $plan['monthly_pageviews'] ?? 10000);
$usedPv = (int) ($usage['pageviews_count'] ?? 0);
$usagePct = $quotaLimit > 0 ? min(100, round(($usedPv / $quotaLimit) * 100, 1)) : 0;
$quotaStatus = (string) ($usage['status'] ?? 'ok');
$graceEndsAt = $usage['grace_ends_at'] ?? null;
$pendingDowngrade = (int) ($subscription['downgrade_pending_selection'] ?? 0) === 1;
$lockedSitesCount = 0;
foreach ($sites as $s) {
    if (!empty($s['is_locked'])) {
        $lockedSitesCount++;
    }
}

// Check existing share link for active site
$activeShare = null;
if ($activeSite !== null) {
    $activeShare = Database::fetchOne(
        'SELECT token, is_active, views_count FROM share_links WHERE site_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 1',
        [(int) $activeSite['id']]
    );
}

$formatDur = static function (int $sec): string {
    if ($sec <= 0) {
        return '0d';
    }
    if ($sec < 60) {
        return $sec . 'd';
    }
    $m = intdiv($sec, 60);
    $s = $sec % 60;
    return $m . 'm ' . ($s > 0 ? $s . 'd' : '');
};

$hasTraffic = (int) ($summary['pageviews'] ?? 0) > 0;
if (!$hasTraffic): ?>
    <div class="mb-4 rounded-xl border border-dashed border-emerald-300 bg-emerald-50/70 px-4 py-3 text-xs text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/30 dark:text-emerald-300">
        <strong><?= Security::e(Brand::MICROCOPY['empty']) ?></strong>
        <span class="mt-0.5 block text-emerald-700/80 dark:text-emerald-400/80"><?= Security::e(Brand::tagline()) ?></span>
    </div>
<?php endif; ?>

<?php
$renderDimList = static function (array $items, string $emptyMsg, string $suffix = '') : void {
    if ($items === []) {
        echo '<div class="py-6 text-center text-xs text-slate-400 dark:text-slate-500">' . Security::e($emptyMsg) . '</div>';
        return;
    }
    $maxHits = max(1, (int) $items[0]['hits']);
    echo '<div class="space-y-2.5">';
    foreach ($items as $item) {
        $pct = min(100, round(((int) $item['hits'] / $maxHits) * 100));
        echo '<div class="space-y-1">';
        echo '<div class="flex items-center justify-between gap-2 text-xs">';
        echo '<span class="truncate font-medium text-slate-700 dark:text-slate-200" title="' . Security::e((string) $item['value']) . '">' . Security::e((string) $item['value']) . Security::e($suffix) . '</span>';
        echo '<div class="flex items-center gap-2 shrink-0 tabular-nums">';
        echo '<span class="font-semibold text-slate-900 dark:text-white">' . number_format((int) $item['hits']) . '</span>';
        echo '<span class="text-[11px] text-slate-400">(' . number_format((int) $item['unique_visitors']) . ' UV)</span>';
        echo '</div></div>';
        echo '<div class="h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-full rounded-full bg-emerald-500 dark:bg-emerald-400" style="width:' . $pct . '%"></div></div>';
        echo '</div>';
    }
    echo '</div>';
};
?>

<!-- Quota Grace Period / 80% Warning / Downgrade Alerts -->
<?php if ($pendingDowngrade || $lockedSitesCount > 0): ?>
    <div class="mb-5 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/40 dark:text-amber-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="font-semibold">Penyesuaian Batas Domain Aktif (Aturan Downgrade)</div>
            <p class="text-xs mt-0.5">
                Terdapat <strong><?= $lockedSitesCount ?> domain terkunci</strong> karena batas paket <strong><?= Security::e((string) $plan['name']) ?></strong> (maks <?= (int) $plan['max_domains'] ?> domain aktif).
            </p>
        </div>
        <a href="/app/billing#downgradePanel" class="from-btn-primary text-xs shrink-0">Pilih Domain Aktif</a>
    </div>
<?php endif; ?>

<?php if ($quotaStatus === 'paused'): ?>
    <div class="mb-5 rounded-xl border border-rose-300 bg-rose-50 p-4 text-sm text-rose-900 dark:border-rose-700/60 dark:bg-rose-950/40 dark:text-rose-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="font-semibold">Pencatatan Pageview Dijeda (Kuota &amp; Grace Period Habis)</div>
            <p class="text-xs mt-0.5">Pemakaian bulan ini mencapai <?= number_format($usedPv) ?> / <?= number_format($quotaLimit) ?> pageview. Upgrade paket untuk melanjutkan pencatatan otomatis.</p>
        </div>
        <a href="/app/billing" class="from-btn-primary text-xs shrink-0">Upgrade Paket Sekarang</a>
    </div>
<?php elseif ($quotaStatus === 'grace'): ?>
    <div class="mb-5 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/40 dark:text-amber-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="font-semibold">Kuota Bulanan 100% — Masa Tenggang (Grace Period) Aktif</div>
            <p class="text-xs mt-0.5">
                Pencatatan tetap berjalan sampai <strong><?= Security::e((string) $graceEndsAt) ?> UTC</strong>. Upgrade sebelum masa tenggang berakhir agar tidak dijeda otomatis.
            </p>
        </div>
        <a href="/app/billing" class="from-btn-primary text-xs shrink-0">Tambah Kuota / Upgrade</a>
    </div>
<?php elseif ($quotaStatus === 'warning_80' || $usagePct >= 80): ?>
    <div class="mb-5 rounded-xl border border-amber-200 bg-amber-50/80 px-4 py-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/30 dark:text-amber-200 flex items-center justify-between gap-2">
        <span>Pemakaian kuota bulan ini sudah mencapai <strong><?= $usagePct ?>%</strong> (<?= number_format($usedPv) ?> / <?= number_format($quotaLimit) ?> pageview).</span>
        <a href="/app/billing" class="font-semibold underline shrink-0">Kelola Kuota</a>
    </div>
<?php endif; ?>

<?php if ($activeSite === null): ?>
    <div class="from-card p-10 text-center space-y-4">
        <h2 class="text-lg font-bold text-slate-900 dark:text-white">Belum Ada Domain Terdaftar</h2>
        <p class="text-sm text-slate-500 dark:text-slate-400 max-w-md mx-auto">
            Tambahkan domain pertama Anda dan pasang snippet <code>&lt;script defer src=".../t.js"&gt;&lt;/script&gt;</code> untuk mulai melihat analitik real-time.
        </p>
        <div class="flex justify-center gap-3">
            <a href="/app/sites?new=1" class="from-btn-primary">Tambah Domain Pertama</a>
            <a href="/demo" class="from-btn-secondary">Coba Live Tracking Tester</a>
        </div>
    </div>
<?php else: ?>

<!-- Top Controls & Filters -->
<div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between mb-6">
    <div class="flex flex-wrap items-center gap-3">
        <!-- Real-Time Active Visitors Pill -->
        <div class="inline-flex items-center gap-2.5 rounded-full border border-emerald-200 bg-emerald-50 px-3.5 py-1.5 text-xs font-semibold text-emerald-800 dark:border-emerald-800/70 dark:bg-emerald-950/50 dark:text-emerald-300">
            <span class="relative flex h-2.5 w-2.5">
                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-emerald-500"></span>
            </span>
            <span><strong id="rtVisitorsCount" class="tabular-nums"><?= (int) $realtime['active_visitors'] ?></strong> pengunjung aktif (5 mnt)</span>
        </div>

        <a href="/demo?site_id=<?= (int) $activeSite['id'] ?>" class="from-btn-ghost text-xs">
            Live Tester (/demo) &rarr;
        </a>
    </div>

    <!-- Date Range Filters + Export Actions -->
    <div class="flex flex-wrap items-center gap-2">
        <div class="inline-flex rounded-lg border border-slate-200 bg-white p-0.5 dark:border-slate-800 dark:bg-slate-900 text-xs">
            <?php
            $siteQ = 'site_id=' . (int) $activeSite['id'];
            $ranges = ['today' => 'Hari ini', '7d' => '7 Hari', '30d' => '30 Hari'];
            foreach ($ranges as $rk => $rlabel):
                $isAct = ($analytics['range']['range'] ?? '7d') === $rk;
            ?>
                <a href="/app?<?= $siteQ ?>&range=<?= $rk ?>"
                   class="rounded-md px-3 py-1.5 font-medium transition <?= $isAct ? 'bg-emerald-600 text-white dark:bg-emerald-500 dark:text-slate-950' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300' ?>">
                    <?= $rlabel ?>
                </a>
            <?php endforeach; ?>
            <button type="button" id="toggleCustomRangeBtn"
                    class="rounded-md px-3 py-1.5 font-medium transition <?= ($analytics['range']['range'] ?? '') === 'custom' ? 'bg-emerald-600 text-white dark:bg-emerald-500 dark:text-slate-950' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300' ?>">
                Custom
            </button>
        </div>

        <!-- Export CSV -->
        <?php if (!empty($gates['export_csv'])): ?>
            <a href="/api/export.php?site_id=<?= (int) $activeSite['id'] ?>&format=csv&from=<?= Security::e((string) $analytics['range']['from']) ?>&to=<?= Security::e((string) $analytics['range']['to']) ?>"
               class="from-btn-secondary text-xs">Export CSV</a>
        <?php else: ?>
            <a href="/app/billing" class="from-btn-ghost text-xs opacity-75" title="Tersedia di Starter &amp; Premium">Export CSV (Starter)</a>
        <?php endif; ?>

        <!-- Export XLSX -->
        <?php if (!empty($gates['export_xlsx'])): ?>
            <a href="/api/export.php?site_id=<?= (int) $activeSite['id'] ?>&format=xlsx&from=<?= Security::e((string) $analytics['range']['from']) ?>&to=<?= Security::e((string) $analytics['range']['to']) ?>"
               class="from-btn-secondary text-xs">Export .xlsx</a>
        <?php else: ?>
            <a href="/app/billing" class="from-btn-ghost text-xs opacity-75" title="Khusus paket Premium">Export .xlsx (Premium)</a>
        <?php endif; ?>

        <!-- Share Link Button -->
        <?php if (!empty($gates['share_link'])): ?>
            <button type="button" id="createShareBtn" class="from-btn-secondary text-xs" data-site-id="<?= (int) $activeSite['id'] ?>" data-csrf="<?= Security::e($csrfToken) ?>">
                <?= $activeShare !== null ? 'Salin Share Link' : 'Buat Share Link' ?>
            </button>
        <?php endif; ?>
    </div>
</div>

<!-- Custom Date Range Bar -->
<form id="customRangeForm" method="GET" action="/app" class="mb-5 flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white p-3.5 dark:border-slate-800 dark:bg-[#0e1614] <?= ($analytics['range']['range'] ?? '') === 'custom' ? '' : 'hidden' ?>">
    <input type="hidden" name="site_id" value="<?= (int) $activeSite['id'] ?>">
    <input type="hidden" name="range" value="custom">
    <div class="flex items-center gap-2 text-xs">
        <label class="text-slate-500">Dari:</label>
        <input type="date" name="from" value="<?= Security::e((string) $analytics['range']['from']) ?>" class="from-input py-1 text-xs">
    </div>
    <div class="flex items-center gap-2 text-xs">
        <label class="text-slate-500">Sampai:</label>
        <input type="date" name="to" value="<?= Security::e((string) $analytics['range']['to']) ?>" class="from-input py-1 text-xs">
    </div>
    <button type="submit" class="from-btn-primary text-xs">Terapkan</button>
    <span class="text-[11px] text-slate-400">Timezone domain: <?= Security::e((string) $activeSite['timezone']) ?> &middot; Retensi paket: <?= (int) $plan['retention_days'] ?> hari</span>
</form>

<!-- Share Link Inline Banner (if active or just generated) -->
<div id="shareLinkBanner" class="<?= $activeShare !== null ? '' : 'hidden' ?> mb-5 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-200 bg-emerald-50/70 px-4 py-2.5 text-xs dark:border-emerald-800/60 dark:bg-emerald-950/30">
    <div class="flex items-center gap-2 truncate">
        <span class="font-semibold text-emerald-800 dark:text-emerald-300">Share Link Read-Only:</span>
        <a id="shareLinkUrl" target="_blank" href="<?= $activeShare !== null ? '/share/' . Security::e((string) $activeShare['token']) : '#' ?>" class="font-mono underline text-emerald-700 dark:text-emerald-400 truncate">
            <?= $activeShare !== null ? Security::e($appUrl . '/share/' . $activeShare['token']) : '' ?>
        </a>
    </div>
    <button type="button" id="revokeShareBtn" class="text-rose-600 hover:underline dark:text-rose-400 shrink-0" data-site-id="<?= (int) $activeSite['id'] ?>" data-csrf="<?= Security::e($csrfToken) ?>">Nonaktifkan</button>
</div>

<!-- 4 KPI Cards -->
<div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4 mb-6">
    <div class="from-card p-5">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400">Unique Visitors</div>
        <div class="mt-2 text-3xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums"><?= number_format((int) $kpis['unique_visitors']) ?></div>
        <div class="mt-1 text-[11px] text-slate-400">Hash privasi harian (tanpa simpan IP)</div>
    </div>
    <div class="from-card p-5">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400">Total Pageviews</div>
        <div class="mt-2 text-3xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums"><?= number_format((int) $kpis['pageviews']) ?></div>
        <div class="mt-1 text-[11px] text-slate-400"><?= number_format((int) $kpis['sessions']) ?> sesi tercatat</div>
    </div>
    <div class="from-card p-5">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400">Bounce Rate</div>
        <div class="mt-2 text-3xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums"><?= number_format((float) $kpis['bounce_rate'], 1) ?>%</div>
        <div class="mt-1 text-[11px] text-slate-400">Sesi 1 halaman</div>
    </div>
    <div class="from-card p-5">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400">Rata-rata Durasi Aktif</div>
        <div class="mt-2 text-3xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums"><?= Security::e($formatDur((int) $kpis['avg_duration_sec'])) ?></div>
        <div class="mt-1 text-[11px] text-slate-400">Heartbeat tab aktif</div>
    </div>
</div>

<!-- Main Trend Chart -->
<div class="from-card p-5 mb-6">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
        <div>
            <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Trafik Harian (Pageviews &amp; Unique Visitors)</h2>
            <p class="text-xs text-slate-400"><?= Security::e((string) $analytics['range']['from']) ?> s/d <?= Security::e((string) $analytics['range']['to']) ?> (<?= Security::e((string) $activeSite['timezone']) ?>)</p>
        </div>
        <div class="flex items-center gap-4 text-xs">
            <span class="inline-flex items-center gap-1.5 text-slate-600 dark:text-slate-300"><span class="h-2.5 w-2.5 rounded-full bg-emerald-500"></span> Pageviews</span>
            <span class="inline-flex items-center gap-1.5 text-slate-600 dark:text-slate-300"><span class="h-2.5 w-2.5 rounded-full bg-sky-500"></span> Unique Visitors</span>
        </div>
    </div>
    <div id="trafficTrendChart" class="w-full min-h-[220px]"></div>
</div>

<!-- Dimensions Grid -->
<div class="grid gap-5 lg:grid-cols-2 mb-6">
    <!-- Top Pages -->
    <div class="from-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-4">Halaman Terpopuler (Top Pages)</h3>
        <?php $renderDimList($dims['page'] ?? [], 'Belum ada pageview pada rentang ini.'); ?>
    </div>

    <!-- Top Referrers (Starter+) -->
    <div class="from-card p-5">
        <div class="flex items-center justify-between mb-4">
            <h3 class="text-sm font-semibold text-slate-900 dark:text-white">Sumber Referrer</h3>
            <?php if (empty($gates['starter_dimensions'])): ?>
                <span class="from-badge bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300">Starter+</span>
            <?php endif; ?>
        </div>
        <?php if (!empty($gates['starter_dimensions'])): ?>
            <?php $renderDimList($dims['referrer'] ?? [], 'Belum ada data referrer.'); ?>
        <?php else: ?>
            <div class="rounded-xl border border-dashed border-slate-200 p-6 text-center dark:border-slate-800 space-y-2">
                <p class="text-xs text-slate-500 dark:text-slate-400">Analisis Referrer, OS, Browser, dan UTM tersedia mulai paket Starter.</p>
                <a href="/app/billing" class="from-btn-primary text-xs">Upgrade ke Starter (Rp25.000/bln)</a>
            </div>
        <?php endif; ?>
    </div>

    <!-- Countries & Cities -->
    <div class="from-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-4">Negara Pengunjung</h3>
        <?php $renderDimList($dims['country'] ?? [], 'Belum ada data lokasi GeoIP.'); ?>

        <div class="mt-6 pt-5 border-t border-slate-100 dark:border-slate-800">
            <div class="flex items-center justify-between mb-3">
                <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">Kota (GeoLite2 / CDN)</h4>
                <?php if (empty($gates['city'])): ?>
                    <span class="from-badge bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300">Premium</span>
                <?php endif; ?>
            </div>
            <?php if (!empty($gates['city'])): ?>
                <?php $renderDimList($dims['city'] ?? [], 'Data kota belum tersedia (pasang GeoLite2-City.mmdb atau header CDN).'); ?>
            <?php else: ?>
                <p class="text-xs text-slate-400 dark:text-slate-500">Metrik kota tersedia khusus paket <a href="/app/billing" class="text-emerald-600 underline dark:text-emerald-400">Premium</a>.</p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Devices, Browser & OS -->
    <div class="from-card p-5 space-y-6">
        <div>
            <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3">Tipe Perangkat</h3>
            <?php $renderDimList($dims['device'] ?? [], 'Belum ada data perangkat.'); ?>
        </div>
        <?php if (!empty($gates['starter_dimensions'])): ?>
            <div class="grid gap-4 sm:grid-cols-2 pt-4 border-t border-slate-100 dark:border-slate-800">
                <div>
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-500 mb-3">Browser</h4>
                    <?php $renderDimList(array_slice($dims['browser'] ?? [], 0, 5), 'Belum ada data browser.'); ?>
                </div>
                <div>
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-500 mb-3">Sistem Operasi</h4>
                    <?php $renderDimList(array_slice($dims['os'] ?? [], 0, 5), 'Belum ada data OS.'); ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- UTM Campaigns & Custom Events & 404s -->
<div class="grid gap-5 lg:grid-cols-3">
    <!-- UTM -->
    <div class="from-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3">Kampanye UTM</h3>
        <?php if (!empty($gates['starter_dimensions'])): ?>
            <?php $utmItems = $dims['utm_source'] ?? []; ?>
            <?php $renderDimList($utmItems, 'Belum ada kunjungan ber-parameter utm_source.'); ?>
            <?php if (!empty($dims['utm_campaign'])): ?>
                <div class="mt-4 pt-3 border-t border-slate-100 dark:border-slate-800">
                    <div class="text-[11px] font-semibold uppercase text-slate-400 mb-2">UTM Campaign</div>
                    <?php $renderDimList(array_slice($dims['utm_campaign'], 0, 5), '-'); ?>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <p class="text-xs text-slate-400">Tersedia di paket <a href="/app/billing" class="text-emerald-600 underline">Starter</a> &amp; <a href="/app/billing" class="text-emerald-600 underline">Premium</a>.</p>
        <?php endif; ?>
    </div>

    <!-- Custom Events (Premium) -->
    <div class="from-card p-5">
        <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold text-slate-900 dark:text-white">Custom Events</h3>
            <?php if (empty($gates['custom_events'])): ?>
                <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300">Premium</span>
            <?php endif; ?>
        </div>
        <?php if (!empty($gates['custom_events'])): ?>
            <?php $renderDimList($dims['event'] ?? [], 'Belum ada custom event. Panggil window.from.track("nama_event").'); ?>
        <?php else: ?>
            <p class="text-xs text-slate-400">Lacak konversi &amp; klik tombol khusus dengan <code>from.track()</code> di paket <a href="/app/billing" class="text-emerald-600 underline">Premium</a>.</p>
        <?php endif; ?>
    </div>

    <!-- 404 Traffic -->
    <div class="from-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3">Trafik Halaman 404</h3>
        <?php $renderDimList($dims['404_path'] ?? [], 'Tidak ada event 404 pada rentang ini.'); ?>
    </div>
</div>

<script>
(function () {
    var trendData = <?= json_encode($trend, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    var el = document.getElementById('trafficTrendChart');
    if (el && window.FromCharts && trendData) {
        window.FromCharts.renderTrendChart(el, trendData);
    }

    var toggleCustom = document.getElementById('toggleCustomRangeBtn');
    var customForm = document.getElementById('customRangeForm');
    if (toggleCustom && customForm) {
        toggleCustom.addEventListener('click', function () {
            customForm.classList.toggle('hidden');
        });
    }

    // Real-time active visitors 15s polling
    var siteId = <?= (int) $activeSite['id'] ?>;
    var rtEl = document.getElementById('rtVisitorsCount');
    setInterval(function () {
        fetch('/api/stats.php?site_id=' + siteId + '&range=today')
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (j.ok && j.analytics && j.analytics.realtime && rtEl) {
                    rtEl.textContent = String(j.analytics.realtime.active_visitors);
                }
            }).catch(function () {});
    }, 15000);

    // Share link create / revoke
    var shareBtn = document.getElementById('createShareBtn');
    var shareBanner = document.getElementById('shareLinkBanner');
    var shareUrlEl = document.getElementById('shareLinkUrl');
    var appOrigin = window.location.origin;
    if (shareBtn) {
        shareBtn.addEventListener('click', function () {
            var sid = parseInt(shareBtn.getAttribute('data-site-id'), 10);
            var csrf = shareBtn.getAttribute('data-csrf');
            fetch('/api/sites.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ action: 'share_create', site_id: sid, _csrf: csrf })
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (j.ok && j.share_link) {
                    var url = appOrigin + '/share/' + j.share_link.token;
                    shareUrlEl.href = '/share/' + j.share_link.token;
                    shareUrlEl.textContent = url;
                    shareBanner.classList.remove('hidden');
                    if (navigator.clipboard) { navigator.clipboard.writeText(url).catch(function(){}); }
                    if (window.FromApp) window.FromApp.toast('Share link siap disalin: ' + url, 'success');
                } else {
                    if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || 'Gagal membuat share link.', 'error');
                }
            });
        });
    }
    var revokeBtn = document.getElementById('revokeShareBtn');
    if (revokeBtn) {
        revokeBtn.addEventListener('click', function () {
            var sid = parseInt(revokeBtn.getAttribute('data-site-id'), 10);
            var csrf = revokeBtn.getAttribute('data-csrf');
            fetch('/api/sites.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ action: 'share_revoke', site_id: sid, _csrf: csrf })
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (j.ok) {
                    shareBanner.classList.add('hidden');
                    if (window.FromApp) window.FromApp.toast('Share link dinonaktifkan.', 'info');
                }
            });
        });
    }
})();
</script>
<?php endif; ?>
