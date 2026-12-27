<?php

declare(strict_types=1);

use From\Core\Chart;
use From\Core\Security;
use From\Services\ReportService;

/** @var array<string, mixed> $report */
/** @var list<int> $reportYears */
/** @var array<string, mixed> $activeSite */
/** @var array<string, mixed> $plan */

$num = static fn(int|string $n): string => number_format((int) $n, 0, ',', '.');
$flagOf = static function (string $code): string {
    $code = strtoupper(preg_replace('/[^A-Za-z]/', '', $code) ?? '');
    if (strlen($code) !== 2 || $code === 'XX') {
        return '🏳️';
    }
    return mb_chr(0x1F1E6 + ord($code[0]) - 65) . mb_chr(0x1F1E6 + ord($code[1]) - 65);
};
$countryNames = [
    'ID' => 'Indonesia', 'SG' => 'Singapura', 'MY' => 'Malaysia', 'US' => 'Amerika Serikat',
    'GB' => 'Inggris', 'DE' => 'Jerman', 'NL' => 'Belanda', 'JP' => 'Jepang', 'KR' => 'Korea Selatan',
    'CN' => 'Tiongkok', 'IN' => 'India', 'AU' => 'Australia', 'CA' => 'Kanada', 'FR' => 'Prancis',
    'RU' => 'Rusia', 'BR' => 'Brasil', 'TH' => 'Thailand', 'VN' => 'Vietnam', 'PH' => 'Filipina',
    'SA' => 'Arab Saudi', 'AE' => 'UAE', 'TR' => 'Turki', 'ES' => 'Spanyol', 'IT' => 'Italia',
];
$duration = static function (int $seconds): string {
    if ($seconds <= 0) {
        return '0d';
    }
    if ($seconds < 60) {
        return $seconds . 'd';
    }
    $minutes = intdiv($seconds, 60);
    return $seconds % 60 === 0 ? $minutes . 'm' : $minutes . 'm ' . ($seconds % 60) . 'd';
};

$period = $report['period'];
$summary = $report['summary'];
$siteDomain = (string) ($activeSite['domain'] ?? '');
$exportBase = '/app/reports/export?year=' . (int) $period['year'] . '&month=' . (int) $period['month']
    . ($activeSite !== null ? '&site_id=' . (int) $activeSite['id'] : '');

$localeRows = [];
foreach ($report['locales'] as $row) {
    $code = strtoupper((string) $row['code']);
    $localeRows[] = [
        'label' => $flagOf($code) . ' ' . ($countryNames[$code] ?? ($code === 'XX' ? 'Tidak diketahui' : $code)),
        'hits' => (int) $row['hits'],
    ];
}
$durationRows = array_map(static fn(array $r): array => ['label' => (string) $r['label'], 'hits' => (int) $r['sessions']], $report['durations']);
$fileRows = array_map(static fn(array $r): array => ['label' => '.' . (string) $r['type'], 'hits' => (int) $r['hits']], $report['file_types']);
$statusRows = array_map(static fn(array $r): array => ['label' => (string) $r['label'], 'hits' => (int) $r['hits']], $report['http_status']);
$dowRows = array_map(static fn(array $r): array => ['label' => (string) $r['weekday'], 'hits' => (int) $r['pageviews']], $report['days_of_week']);
$monthRows = array_map(static fn(array $r): array => [
    'label' => mb_substr((string) $r['label'], 0, 3) . ' ' . mb_substr((string) $r['label'], -2),
    'value' => (int) $r['pageviews'],
], $report['monthly_history']);
$dayRows = [];
foreach ($report['days_of_month'] as $date => $row) {
    $dayRows[] = ['label' => (string) $row['day'], 'value' => (int) $row['pageviews']];
}
$hourRows = array_map(static fn(array $r): array => ['label' => sprintf('%02d', (int) $r['hour']), 'value' => (int) $r['pageviews']], $report['hours']);
$hasData = (int) $summary['pageviews'] > 0 || (int) $summary['bots'] > 0;
?>

<style>
    @media print {
        #appSidebar, #sidebarBackdrop, #appHeader, #reportToolbar, #toastContainer, #notifDropdown { display: none !important; }
        body { background: #fff !important; }
        main { padding: 0 !important; max-width: none !important; }
        .from-card { box-shadow: none !important; border: 1px solid #e2e8f0 !important; break-inside: avoid; }
        .report-grid { grid-template-columns: repeat(3, minmax(0, 1fr)) !important; }
        @page { size: A4 landscape; margin: 8mm; }
    }
</style>

<div class="mb-3 flex flex-wrap items-end justify-between gap-2">
    <div>
        <h1 class="text-base font-bold text-slate-900 dark:text-white">Periode <?= Security::e((string) $period['label']) ?></h1>
        <p class="text-[10px] text-slate-500 dark:text-slate-400">
            <?= Security::e($siteDomain) ?> · retensi data mentah <?= (int) $period['retention_days'] ?> hari ·
            <?= Security::e((string) $summary['first_seen']) ?> → <?= Security::e((string) $summary['last_seen']) ?> UTC
        </p>
    </div>
    <div id="reportToolbar" class="flex flex-wrap items-end gap-1.5">
        <form method="get" action="/app/reports" class="flex items-end gap-1.5">
            <select name="month" class="from-input py-1 text-[11px]" aria-label="Bulan">
                <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= $m ?>" <?= (int) $period['month'] === $m ? 'selected' : '' ?>><?= Security::e(ReportService::monthLabel($m)) ?></option>
                <?php endfor; ?>
            </select>
            <select name="year" class="from-input py-1 text-[11px]" aria-label="Tahun">
                <?php foreach ($reportYears as $year): ?>
                    <option value="<?= (int) $year ?>" <?= (int) $period['year'] === (int) $year ? 'selected' : '' ?>><?= (int) $year ?></option>
                <?php endforeach; ?>
                <?php if (!in_array((int) $period['year'], $reportYears, true)): ?>
                    <option value="<?= (int) $period['year'] ?>" selected><?= (int) $period['year'] ?></option>
                <?php endif; ?>
            </select>
            <button type="submit" class="from-btn-primary py-1 text-[11px]">Tampilkan</button>
        </form>
        <button type="button" id="exportJpgBtn" class="from-btn-secondary py-1 text-[11px]">Unduh JPG</button>
        <a href="<?= Security::e($exportBase) ?>&amp;format=svg&amp;dl=1" class="from-btn-secondary py-1 text-[11px]">SVG</a>
        <button type="button" id="printBtn" class="from-btn-secondary py-1 text-[11px]">Cetak</button>
    </div>
</div>

<?php if (!$hasData): ?>
    <div class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-[11px] text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
        Belum ada data untuk periode ini. Data mentah hanya disimpan sesuai retensi paket —
        coba pilih bulan berjalan atau cek pemasangan snippet.
    </div>
<?php endif; ?>

<!-- KPI strip -->
<div class="mb-2 grid grid-cols-2 gap-1.5 sm:grid-cols-4 xl:grid-cols-7">
    <?php
    $kpis = [
        ['Pageview', $num($summary['pageviews']), 'text-slate-900 dark:text-white'],
        ['Visitor', $num($summary['unique_visitors']), 'text-slate-900 dark:text-white'],
        ['Sesi', $num($summary['sessions']), 'text-slate-900 dark:text-white'],
        ['Hal/sesi', (string) $summary['pages_per_session'], 'text-slate-900 dark:text-white'],
        ['Durasi', $duration((int) $summary['avg_duration_sec']), 'text-slate-900 dark:text-white'],
        ['404', $num($summary['not_found']), (int) $summary['not_found'] > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-slate-900 dark:text-white'],
        ['Bot', $num($summary['bots']), 'text-slate-500 dark:text-slate-400'],
    ];
    foreach ($kpis as $kpi): ?>
        <div class="from-card px-2.5 py-1.5">
            <div class="text-[9px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500"><?= Security::e($kpi[0]) ?></div>
            <div class="text-sm font-bold tabular-nums <?= $kpi[2] ?>"><?= Security::e($kpi[1]) ?></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="report-grid grid grid-cols-1 gap-2 md:grid-cols-2 xl:grid-cols-4">

    <!-- Monthly history -->
    <section class="from-card p-2.5 xl:col-span-2">
        <h2 class="mb-1 flex items-center justify-between text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
            <span>Monthly history</span>
            <span class="font-normal normal-case text-slate-400">12 bulan · pageview</span>
        </h2>
        <?= Chart::bars($monthRows, 84) ?>
    </section>

    <!-- Devices donut -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Devices</h2>
        <div class="flex items-center gap-2">
            <?= Chart::donut($report['devices'], 'label', 'hits', 76, 4) ?>
            <?= Chart::legend($report['devices'], 'label', 'hits', 4) ?>
        </div>
    </section>

    <!-- HTTP status donut -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">HTTP status</h2>
        <div class="flex items-center gap-2">
            <?= Chart::donut($statusRows, 'label', 'hits', 76, 4) ?>
            <?= Chart::legend($statusRows, 'label', 'hits', 4) ?>
        </div>
    </section>

    <!-- Days of month -->
    <section class="from-card p-2.5 xl:col-span-2">
        <h2 class="mb-1 flex items-center justify-between text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
            <span>Days of month</span>
            <span class="font-normal normal-case text-slate-400">tren harian</span>
        </h2>
        <?= Chart::area($dayRows, 72) ?>
    </section>

    <!-- Days of week -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Days of week</h2>
        <?= Chart::hbars($dowRows, 'label', 'hits', 7) ?>
    </section>

    <!-- Visit duration -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Visit duration</h2>
        <?= Chart::hbars($durationRows, 'label', 'hits', 6) ?>
    </section>

    <!-- Hours -->
    <section class="from-card p-2.5 xl:col-span-2">
        <h2 class="mb-1 flex items-center justify-between text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
            <span>Hours (UTC)</span>
            <span class="font-normal normal-case text-slate-400">distribusi 24 jam</span>
        </h2>
        <?= Chart::bars($hourRows, 72) ?>
    </section>

    <!-- Locales -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Locales (TOP <?= ReportService::TOP ?>)</h2>
        <?= Chart::hbars($localeRows, 'label', 'hits', 8) ?>
    </section>

    <!-- OS -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Operating systems</h2>
        <div class="flex items-center gap-2">
            <?= Chart::donut($report['os'], 'label', 'hits', 76, 5) ?>
            <?= Chart::legend($report['os'], 'label', 'hits', 5) ?>
        </div>
    </section>

    <!-- Browsers -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Browsers</h2>
        <?= Chart::hbars($report['browsers'], 'label', 'hits', 6) ?>
    </section>

    <!-- Connect from -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Connect to site from</h2>
        <?= Chart::hbars($report['connect_from'], 'label', 'hits', 6) ?>
    </section>

    <!-- File type -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">File type</h2>
        <div class="flex items-center gap-2">
            <?= Chart::donut($fileRows, 'label', 'hits', 76, 5) ?>
            <?= Chart::legend($fileRows, 'label', 'hits', 5) ?>
        </div>
    </section>

    <!-- Pages URL -->
    <section class="from-card p-2.5 xl:col-span-2">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Pages-URL (TOP <?= ReportService::TOP ?>)</h2>
        <?php
        $pageRows = array_map(static fn(array $r): array => ['label' => (string) $r['path'], 'hits' => (int) $r['hits']], $report['pages_url']);
        echo Chart::hbars($pageRows, 'label', 'hits', 8);
        ?>
    </section>

    <!-- Downloads -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Downloads</h2>
        <?php if ($report['downloads'] === []): ?>
            <p class="py-3 text-center text-[10px] text-slate-400">
                <?= empty($report['plan_gates']['downloads']) ? 'Tersedia mulai paket Starter.' : 'Tidak ada unduhan.' ?>
            </p>
        <?php else: ?>
            <?= Chart::hbars(array_map(static fn(array $r): array => ['label' => (string) $r['path'], 'hits' => (int) $r['hits']], $report['downloads']), 'label', 'hits', 6) ?>
        <?php endif; ?>
    </section>

    <!-- Robots -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Robots / spiders</h2>
        <?php if ($report['robots'] === []): ?>
            <p class="py-3 text-center text-[10px] text-slate-400">Belum ada bot tercatat.</p>
        <?php else: ?>
            <?= Chart::hbars(array_map(static fn(array $r): array => ['label' => (string) $r['bot_name'], 'hits' => (int) $r['hits']], $report['robots']), 'label', 'hits', 7) ?>
        <?php endif; ?>
    </section>

    <!-- Search keyphrases -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Search keyphrases</h2>
        <?php if ($report['search_keyphrases'] === []): ?>
            <p class="py-3 text-center text-[10px] text-slate-400">
                <?= empty($report['plan_gates']['search']) ? 'Tersedia mulai paket Starter.' : 'Belum ada kunjungan pencarian.' ?>
            </p>
        <?php else: ?>
            <?= Chart::hbars(array_map(static fn(array $r): array => ['label' => (string) $r['phrase'], 'hits' => (int) $r['hits']], $report['search_keyphrases']), 'label', 'hits', 6) ?>
        <?php endif; ?>
    </section>

    <!-- Search keywords -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Search keywords</h2>
        <?php if ($report['search_keywords'] === []): ?>
            <p class="py-3 text-center text-[10px] text-slate-400">Belum ada kata kunci.</p>
        <?php else: ?>
            <div class="flex flex-wrap gap-1">
                <?php foreach (array_slice($report['search_keywords'], 0, 14) as $row): ?>
                    <span class="rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                        <?= Security::e((string) $row['keyword']) ?><span class="ml-1 text-slate-400"><?= $num($row['hits']) ?></span>
                    </span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- Hosts -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Hosts (anonymized)</h2>
        <?php if ($report['hosts'] === []): ?>
            <p class="py-3 text-center text-[10px] text-slate-400">
                <?= empty($report['plan_gates']['hosts']) ? 'Tersedia mulai paket Starter.' : 'Belum ada data.' ?>
            </p>
        <?php else: ?>
            <?= Chart::hbars(array_map(static fn(array $r): array => ['label' => substr((string) $r['visitor_hash'], 0, 10) . '…', 'hits' => (int) $r['hits']], $report['hosts']), 'label', 'hits', 6) ?>
            <p class="mt-1 text-[9px] text-slate-400 dark:text-slate-500">IP mentah tidak disimpan (visitor hash harian).</p>
        <?php endif; ?>
    </section>

    <!-- Authenticated users -->
    <section class="from-card p-2.5">
        <h2 class="mb-1 text-[9px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Authenticated users</h2>
        <p class="text-[10px] leading-snug text-slate-500 dark:text-slate-400">
            Kosong by design — From tidak menerima atau menyimpan identitas login pengunjung (Invariant #1).
            Statistik tetap lengkap tanpa perlu cookie pihak ketiga.
        </p>
    </section>
</div>

<p class="mt-2 text-[9px] text-slate-400 dark:text-slate-500">
    Sumber: <code>raw_events</code>, <code>daily_site_stats</code>, <code>bot_hits</code> · dibuat <?= Security::e(gmdate('Y-m-d H:i')) ?> UTC ·
    Ekspor JPG dirender di browser dari data yang sama (tanpa layanan pihak ketiga).
</p>

<script>
    (function () {
        var exportUrl = <?= json_encode($exportBase . '&format=svg', JSON_UNESCAPED_SLASHES) ?>;
        var fileName = <?= json_encode('from-report-' . $siteDomain . '-' . $period['year'] . '-' . sprintf('%02d', $period['month']) . '.jpg', JSON_UNESCAPED_SLASHES) ?>;
        var jpgBtn = document.getElementById('exportJpgBtn');
        var printBtn = document.getElementById('printBtn');

        if (printBtn) {
            printBtn.addEventListener('click', function () { window.print(); });
        }
        if (!jpgBtn) {
            return;
        }
        jpgBtn.addEventListener('click', function () {
            var original = jpgBtn.textContent;
            jpgBtn.disabled = true;
            jpgBtn.textContent = 'Menyiapkan…';

            fetch(exportUrl, { credentials: 'same-origin' })
                .then(function (response) {
                    if (!response.ok) { throw new Error('HTTP ' + response.status); }
                    return response.text();
                })
                .then(function (svg) {
                    var blob = new Blob([svg], { type: 'image/svg+xml;charset=utf-8' });
                    var url = URL.createObjectURL(blob);
                    var image = new Image();
                    image.onload = function () {
                        var scale = 2;
                        var canvas = document.createElement('canvas');
                        canvas.width = Math.round(image.width * scale) || 1600;
                        canvas.height = Math.round(image.height * scale) || 2200;
                        var ctx = canvas.getContext('2d');
                        ctx.fillStyle = '#ffffff';
                        ctx.fillRect(0, 0, canvas.width, canvas.height);
                        ctx.drawImage(image, 0, 0, canvas.width, canvas.height);
                        URL.revokeObjectURL(url);
                        var link = document.createElement('a');
                        link.download = fileName;
                        link.href = canvas.toDataURL('image/jpeg', 0.94);
                        link.click();
                        jpgBtn.disabled = false;
                        jpgBtn.textContent = original;
                    };
                    image.onerror = function () {
                        URL.revokeObjectURL(url);
                        window.open(exportUrl, '_blank');
                        jpgBtn.disabled = false;
                        jpgBtn.textContent = original;
                    };
                    image.src = url;
                })
                .catch(function () {
                    window.open(exportUrl, '_blank');
                    jpgBtn.disabled = false;
                    jpgBtn.textContent = original;
                });
        });
    })();
</script>
