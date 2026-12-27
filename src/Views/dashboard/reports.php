<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\ReportService;

/** @var array<string, mixed> $report */
/** @var list<int> $reportYears */
/** @var array<string, mixed>|null $activeSite */

$num = static fn(int|float $n): string => number_format((float) $n, 0, ',', '.');
$dec = static fn(int|float $n): string => number_format((float) $n, (fmod((float) $n, 1.0) === 0.0 ? 0 : 1), ',', '.');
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
        return '0 detik';
    }
    if ($seconds < 60) {
        return $seconds . ' detik';
    }
    $minutes = intdiv($seconds, 60);
    $rest = $seconds % 60;
    return $rest === 0 ? $minutes . ' menit' : $minutes . 'm ' . $rest . 'd';
};
$palette = ['#059669', '#0ea5e9', '#8b5cf6', '#f59e0b', '#ef4444', '#14b8a6', '#6366f1', '#64748b'];

$period = $report['period'];
$summary = $report['summary'];
$gates = $report['plan_gates'];
$siteDomain = (string) ($activeSite['domain'] ?? 'belum ada domain');
$totalPageviews = max(1, (int) $summary['pageviews']);
$exportBase = '/app/reports/export?year=' . (int) $period['year'] . '&month=' . (int) $period['month']
    . ($activeSite !== null ? '&site_id=' . (int) $activeSite['id'] : '');

/** Baris meter: label + batang + angka + persen (parameter selalu terbaca). */
$meter = static function (array $rows, string $labelKey, string $valueKey, int $limit = 6, ?callable $labeler = null) use ($num, $palette): string {
    $rows = array_slice($rows, 0, $limit);
    if ($rows === []) {
        return '<p class="py-2 text-[11px] text-slate-400">' . t('No data for this period.') . '</p>';
    }
    $max = 1;
    $total = 0;
    foreach ($rows as $row) {
        $max = max($max, (int) ($row[$valueKey] ?? 0));
        $total += (int) ($row[$valueKey] ?? 0);
    }
    $html = '<ul class="space-y-1.5">';
    foreach ($rows as $index => $row) {
        $value = (int) ($row[$valueKey] ?? 0);
        $width = max(1.5, ($value / $max) * 100);
        $label = $labeler !== null ? $labeler($row) : (string) ($row[$labelKey] ?? '');
        $pct = $total > 0 ? round(($value / $total) * 100, 1) : 0.0;
        $html .= '<li class="flex items-center gap-2">'
            . '<span class="w-[42%] shrink-0 truncate text-[11px] text-slate-600 dark:text-slate-300" title="' . Security::e($label) . '">' . Security::e($label) . '</span>'
            . '<span class="relative h-1.5 min-w-0 flex-1 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">'
            . '<span class="absolute inset-y-0 left-0 rounded-full" style="width:' . number_format($width, 1, '.', '') . '%;background:' . $palette[$index % count($palette)] . '"></span></span>'
            . '<span class="w-12 shrink-0 text-right text-[11px] font-medium tabular-nums text-slate-700 dark:text-slate-200">' . $num($value) . '</span>'
            . '<span class="w-10 shrink-0 text-right text-[10px] tabular-nums text-slate-400">' . number_format($pct, 1, ',', '.') . '%</span>'
            . '</li>';
    }
    return $html . '</ul>';
};

$monthRows = $report['monthly_history'];
$dayRows = array_values($report['days_of_month']);
$hourRows = $report['hours'];
$localeRows = [];
foreach ($report['locales'] as $row) {
    $code = strtoupper((string) $row['code']);
    $localeRows[] = [
        'flag' => $flagOf($code) . ' ',
        'label' => ($countryNames[$code] ?? ($code === 'XX' ? t('Unknown') : $code)),
        'hits' => (int) $row['hits'],
    ];
}
$charts = [
    'monthly' => [
        'type' => 'bar',
        'label' => 'Pageview',
        'labels' => array_map(static fn(array $r): string => mb_substr((string) $r['label'], 0, 3) . ' ' . mb_substr((string) $r['label'], -2), $monthRows),
        'values' => array_map(static fn(array $r): int => (int) $r['pageviews'], $monthRows),
    ],
    'days' => [
        'type' => 'line',
        'label' => 'Pageview harian',
        'labels' => array_map(static fn(array $r): string => (string) $r['day'], $dayRows),
        'values' => array_map(static fn(array $r): int => (int) $r['pageviews'], $dayRows),
    ],
    'hours' => [
        'type' => 'bar',
        'label' => 'Pageview per jam (UTC)',
        'labels' => array_map(static fn(array $r): string => sprintf('%02d', (int) $r['hour']), $hourRows),
        'values' => array_map(static fn(array $r): int => (int) $r['pageviews'], $hourRows),
    ],
    'devices' => [
        'type' => 'doughnut',
        'label' => 'Device',
        'labels' => array_map(static fn(array $r): string => ucfirst((string) $r['label']), $report['devices']),
        'values' => array_map(static fn(array $r): int => (int) $r['hits'], $report['devices']),
    ],
    'os' => [
        'type' => 'doughnut',
        'label' => 'OS',
        'labels' => array_map(static fn(array $r): string => (string) $r['label'], $report['os']),
        'values' => array_map(static fn(array $r): int => (int) $r['hits'], $report['os']),
    ],
    'status' => [
        'type' => 'doughnut',
        'label' => 'HTTP status',
        'labels' => array_map(static fn(array $r): string => (string) $r['label'], $report['http_status']),
        'values' => array_map(static fn(array $r): int => (int) $r['hits'], $report['http_status']),
    ],
    'filetype' => [
        'type' => 'doughnut',
        'label' => 'File type',
        'labels' => array_map(static fn(array $r): string => '.' . (string) $r['type'], $report['file_types']),
        'values' => array_map(static fn(array $r): int => (int) $r['hits'], $report['file_types']),
    ],
    'dow' => [
        'type' => 'bar',
        'label' => 'Pageview per hari',
        'labels' => array_map(static fn(array $r): string => (string) $r['weekday'], $report['days_of_week']),
        'values' => array_map(static fn(array $r): int => (int) $r['pageviews'], $report['days_of_week']),
    ],
];

$monthPeak = null;
foreach ($monthRows as $row) {
    if ($monthPeak === null || (int) $row['pageviews'] > (int) $monthPeak['pageviews']) {
        $monthPeak = $row;
    }
}
$dayPeak = null;
foreach ($dayRows as $row) {
    if ($dayPeak === null || (int) $row['pageviews'] > (int) $dayPeak['pageviews']) {
        $dayPeak = $row;
    }
}
$avgPerDay = count($dayRows) > 0 ? (int) round($totalPageviews / count($dayRows)) : 0;
$hourPeak = null;
foreach ($hourRows as $row) {
    if ($hourPeak === null || (int) $row['pageviews'] > (int) $hourPeak['pageviews']) {
        $hourPeak = $row;
    }
}
$deviceTotal = array_sum(array_map(static fn(array $r): int => (int) $r['hits'], $report['devices']));
$topDevice = $report['devices'][0] ?? null;
?>

<style>
    @media print {
        #appSidebar, #sidebarBackdrop, #appHeader, #reportToolbar, #toastContainer, #notifDropdown { display: none !important; }
        body { background: #fff !important; }
        main { padding: 0 !important; max-width: none !important; }
        .report-card { box-shadow: none !important; border: 1px solid #e2e8f0 !important; break-inside: avoid; }
        .report-grid { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; }
        @page { size: A4 portrait; margin: 8mm; }
    }
</style>

<div class="mb-4 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h1 class="text-lg font-bold text-slate-900 dark:text-white"><?= t('Period') ?> <?= Security::e((string) $period['label']) ?></h1>
        <p class="text-[11px] text-slate-500 dark:text-slate-400">
            <?= Security::e($siteDomain) ?> · <?= t('raw data retention') ?> <?= (int) $period['retention_days'] ?> <?= t('days') ?> ·
            <?= Security::e((string) $summary['first_seen']) ?> → <?= Security::e((string) $summary['last_seen']) ?> UTC
        </p>
    </div>
    <div id="reportToolbar" class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
        <form method="get" action="/app/reports" class="flex w-full min-w-0 flex-wrap items-center gap-2 sm:w-auto sm:flex-nowrap">
            <select name="month" class="from-input h-9 min-w-0 flex-1 py-1.5 text-xs sm:w-auto sm:flex-none" aria-label="<?= Security::e(t('Month')) ?>">
                <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= $m ?>" <?= (int) $period['month'] === $m ? 'selected' : '' ?>><?= Security::e(ReportService::monthLabel($m)) ?></option>
                <?php endfor; ?>
            </select>
            <select name="year" class="from-input h-9 min-w-0 flex-1 py-1.5 text-xs sm:w-auto sm:flex-none" aria-label="<?= Security::e(t('Year')) ?>">
                <?php foreach ($reportYears as $year): ?>
                    <option value="<?= (int) $year ?>" <?= (int) $period['year'] === (int) $year ? 'selected' : '' ?>><?= (int) $year ?></option>
                <?php endforeach; ?>
                <?php if (!in_array((int) $period['year'], $reportYears, true)): ?>
                    <option value="<?= (int) $period['year'] ?>" selected><?= (int) $period['year'] ?></option>
                <?php endif; ?>
            </select>
            <button type="submit" class="from-btn-primary h-9 shrink-0 whitespace-nowrap py-1.5 text-xs"><?= t('Show') ?></button>
        </form>
        <button type="button" id="exportJpgBtn" class="from-btn-primary h-9 flex-1 shrink-0 whitespace-nowrap py-1.5 text-xs sm:flex-none"><?= t('Download JPG (A4 portrait)') ?></button>
        <button type="button" id="printBtn" class="from-btn-secondary h-9 flex-1 shrink-0 whitespace-nowrap py-1.5 text-xs sm:flex-none"><?= t('Print') ?></button>
    </div>
</div>

<?php if ((int) $summary['pageviews'] === 0 && (int) $summary['bots'] === 0): ?>
    <div class="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
        <?= t('No data for this period. Raw data is kept only for your plan retention window — try the current month or check the snippet installation.') ?>
    </div>
<?php endif; ?>

<div class="mb-3 grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-8">
    <?php
    $kpis = [
        ['Pageviews', $num((int) $summary['pageviews'])],
        [t('Unique visitors'), $num((int) $summary['unique_visitors'])],
        [t('Sessions'), $num((int) $summary['sessions'])],
        [t('Pages/session'), $dec((float) $summary['pages_per_session'])],
        [t('Avg. duration'), $duration((int) $summary['avg_duration_sec'])],
        ['404 pages', $num((int) $summary['not_found'])],
        [t('Bot hits'), $num((int) $summary['bots'])],
        [t('Average/day'), $num($avgPerDay)],
    ];
    foreach ($kpis as $kpi): ?>
        <div class="report-card from-card px-3 py-2.5">
            <div class="text-[9px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500"><?= Security::e($kpi[0]) ?></div>
            <div class="mt-0.5 text-base font-bold tabular-nums text-slate-900 dark:text-white"><?= Security::e($kpi[1]) ?></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="report-grid grid min-w-0 grid-cols-1 gap-3 lg:grid-cols-2 xl:grid-cols-3">

    <section class="report-card from-card min-w-0 overflow-hidden p-4 xl:col-span-2">
        <div class="mb-3 flex items-start justify-between gap-2">
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Monthly history</h2>
                <p class="mt-0.5 text-[10px] text-slate-400"><?= t('pageviews, last 12 months') ?></p>
            </div>
            <p class="text-right text-[10px] text-slate-400"><?= t('peak') ?><br><span class="text-[12px] font-semibold text-slate-700 dark:text-slate-200"><?= $monthPeak !== null ? Security::e((string) $monthPeak['label']) . ' · ' . $num((int) $monthPeak['pageviews']) : '—' ?></span></p>
        </div>
        <div class="relative h-48 w-full min-w-0"><canvas class="max-w-full" id="chart-monthly"></canvas></div>
        <div class="mt-3 flex flex-wrap gap-1.5">
            <?php foreach ($monthRows as $row): ?>
                <span class="rounded bg-slate-50 px-1.5 py-0.5 text-[10px] tabular-nums text-slate-500 dark:bg-slate-800/60 dark:text-slate-400">
                    <?= Security::e(mb_substr((string) $row['label'], 0, 3)) ?> <?= $num((int) $row['pageviews']) ?>
                </span>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Devices</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= $num($deviceTotal) ?> <?= t('device sessions') ?><?= $topDevice !== null ? ' · ' . t('top:') . ' ' . Security::e(ucfirst((string) $topDevice['label'])) : '' ?></p>
        </div>
        <div class="relative h-48 w-full min-w-0"><canvas class="max-w-full" id="chart-devices"></canvas></div>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4 xl:col-span-2">
        <div class="mb-3 flex items-start justify-between gap-2">
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Days of month</h2>
                <p class="mt-0.5 text-[10px] text-slate-400"><?= t('pageview trend, day 1–') ?><?= count($dayRows) ?> · <?= t('average') ?> <?= $num($avgPerDay) ?>/<?= t('day') ?></p>
            </div>
            <p class="text-right text-[10px] text-slate-400"><?= t('peak') ?><br><span class="text-[12px] font-semibold text-slate-700 dark:text-slate-200"><?= $dayPeak !== null ? $num((int) $dayPeak['pageviews']) . ' · ' . t('day') . ' ' . (int) $dayPeak['day'] : '—' ?></span></p>
        </div>
        <div class="relative h-48 w-full min-w-0"><canvas class="max-w-full" id="chart-days"></canvas></div>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Operating systems</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= $num(array_sum(array_map(static fn(array $r): int => (int) $r['hits'], $report['os']))) ?> <?= t('sessions') ?></p>
        </div>
        <div class="relative h-48 w-full min-w-0"><canvas class="max-w-full" id="chart-os"></canvas></div>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4 xl:col-span-2">
        <div class="mb-3 flex items-start justify-between gap-2">
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Hours (UTC)</h2>
                <p class="mt-0.5 text-[10px] text-slate-400"><?= t('24-hour distribution') ?></p>
            </div>
            <p class="text-right text-[10px] text-slate-400"><?= t('busiest hour') ?><br><span class="text-[12px] font-semibold text-slate-700 dark:text-slate-200"><?= $hourPeak !== null ? sprintf('%02d:00', (int) $hourPeak['hour']) . ' · ' . $num((int) $hourPeak['pageviews']) : '—' ?></span></p>
        </div>
        <div class="relative h-44 w-full min-w-0"><canvas class="max-w-full" id="chart-hours"></canvas></div>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Browsers</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('top browsers') ?></p>
        </div>
        <?= $meter($report['browsers'], 'label', 'hits', 6) ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Days of week</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('pageviews per weekday') ?></p>
        </div>
        <div class="relative h-44 w-full min-w-0"><canvas class="max-w-full" id="chart-dow"></canvas></div>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">HTTP status</h2>
            <p class="mt-0.5 text-[10px] text-slate-400">404: <?= $num((int) $summary['not_found']) ?> · <?= t('the rest succeeded') ?></p>
        </div>
        <div class="relative h-44 w-full min-w-0"><canvas class="max-w-full" id="chart-status"></canvas></div>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">File type</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('most requested extensions') ?></p>
        </div>
        <div class="relative h-44 w-full min-w-0"><canvas class="max-w-full" id="chart-filetype"></canvas></div>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Locales (TOP <?= ReportService::TOP ?>)</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('visitor countries') ?></p>
        </div>
        <?= $meter($localeRows, 'label', 'hits', 8, static fn(array $r): string => $r['flag'] . $r['label']) ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Pages-URL (TOP <?= ReportService::TOP ?>)</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('most opened pages') ?></p>
        </div>
        <?= $meter($report['pages_url'], 'path', 'hits', 8) ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Connect to site from</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('referral sources') ?></p>
        </div>
        <?= $meter($report['connect_from'], 'label', 'hits', 7) ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Visit duration</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('average') ?> <?= $duration((int) $summary['avg_duration_sec']) ?></p>
        </div>
        <?= $meter($report['durations'], 'label', 'sessions', 6) ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Robots / spiders</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('respected bots') ?></p>
        </div>
        <?php if ($report['robots'] === []): ?>
            <p class="py-2 text-[11px] text-slate-400"><?= t('No bots recorded yet.') ?></p>
        <?php else: ?>
            <?= $meter($report['robots'], 'bot_name', 'hits', 7) ?>
        <?php endif; ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Search engines</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('visits from search engines') ?></p>
        </div>
        <?php if (empty($gates['search'])): ?>
            <p class="py-2 text-[11px] text-slate-400"><?= t('Available from the Starter plan.') ?></p>
        <?php else: ?>
            <?= $meter($report['search_engines'], 'label', 'hits', 6) ?>
        <?php endif; ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Search keyphrases</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('search phrases (full URLs are never stored)') ?></p>
        </div>
        <?php if (empty($gates['search'])): ?>
            <p class="py-2 text-[11px] text-slate-400"><?= t('Available from the Starter plan.') ?></p>
        <?php else: ?>
            <?= $meter($report['search_keyphrases'], 'phrase', 'hits', 6) ?>
        <?php endif; ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Search keywords</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('tokens from keyphrases') ?></p>
        </div>
        <?php if (empty($gates['search'])): ?>
            <p class="py-2 text-[11px] text-slate-400"><?= t('Available from the Starter plan.') ?></p>
        <?php elseif ($report['search_keywords'] === []): ?>
            <p class="py-2 text-[11px] text-slate-400"><?= t('No keywords yet.') ?></p>
        <?php else: ?>
            <div class="flex flex-wrap gap-1.5">
                <?php foreach (array_slice($report['search_keywords'], 0, 16) as $row): ?>
                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                        <?= Security::e((string) $row['keyword']) ?><span class="ml-1 font-semibold text-slate-400"><?= $num((int) $row['hits']) ?></span>
                    </span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Downloads</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('downloaded files') ?></p>
        </div>
        <?php if (empty($gates['downloads'])): ?>
            <p class="py-2 text-[11px] text-slate-400"><?= t('Available from the Starter plan.') ?></p>
        <?php elseif ($report['downloads'] === []): ?>
            <p class="py-2 text-[11px] text-slate-400"><?= t('No downloads.') ?></p>
        <?php else: ?>
            <?= $meter($report['downloads'], 'path', 'hits', 6) ?>
        <?php endif; ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Hosts (anonim)</h2>
            <p class="mt-0.5 text-[10px] text-slate-400"><?= t('daily visitor hash, raw IPs are never stored') ?></p>
        </div>
        <?php if (empty($gates['hosts'])): ?>
            <p class="py-2 text-[11px] text-slate-400"><?= t('Available from the Starter plan.') ?></p>
        <?php elseif ($report['hosts'] === []): ?>
            <p class="py-2 text-[11px] text-slate-400"><?= t('No data yet.') ?></p>
        <?php else: ?>
            <?= $meter($report['hosts'], 'visitor_hash', 'hits', 6) ?>
        <?php endif; ?>
    </section>

    <section class="report-card from-card min-w-0 overflow-hidden p-4">
        <div class="mb-3">
            <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Authenticated users</h2>
            <p class="mt-0.5 text-[10px] text-slate-400">kosong by design</p>
        </div>
        <p class="text-[11px] leading-relaxed text-slate-500 dark:text-slate-400">
            From tidak menerima atau menyimpan identitas login pengunjung (Invariant #1), sehingga blok ini
            selalu kosong. Statistik tetap lengkap tanpa cookie pihak ketiga.
        </p>
    </section>
</div>

<?php if (!empty($vitals)): ?>
    <section class="report-card from-card mt-3 min-w-0 overflow-hidden p-4">
        <div class="mb-3 flex items-start justify-between gap-2">
            <div>
                <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Core Web Vitals (RUM 30 hari)</h2>
                <p class="mt-0.5 text-[10px] text-slate-400"><?= t('Measured in the visitor browser without cookies — p75 per metric') ?></p>
            </div>
            <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] text-slate-500 dark:bg-slate-800 dark:text-slate-400">web-vitals</span>
        </div>
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-5">
            <?php foreach ($vitals as $vital): ?>
                <?php
                $badge = match ((string) $vital['rating']) {
                    'good' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300',
                    'poor' => 'bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300',
                    'unknown' => 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400',
                    default => 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
                };
                $display = (string) $vital['metric'] === 'cls'
                    ? number_format((float) $vital['p75'], 3, ',', '.')
                    : ((float) $vital['p75'] >= 1000 ? number_format((float) $vital['p75'] / 1000, 1, ',', '.') . ' s' : number_format((float) $vital['p75'], 0, ',', '.') . ' ms');
                ?>
                <div class="rounded-lg bg-slate-50 px-3 py-2 dark:bg-slate-800/50">
                    <div class="flex items-center justify-between">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= Security::e((string) $vital['label']) ?></span>
                        <span class="rounded-full px-1.5 py-0.5 text-[9px] font-semibold <?= $badge ?>"><?= Security::e((string) $vital['rating']) ?></span>
                    </div>
                    <p class="mt-1 text-sm font-bold tabular-nums text-slate-900 dark:text-white"><?= (int) $vital['samples'] > 0 ? Security::e($display) : '—' ?></p>
                    <p class="text-[10px] text-slate-400"><?= (int) $vital['samples'] ?> sampel · good <?= (int) $vital['good'] ?> · poor <?= (int) $vital['poor'] ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<p class="mt-3 text-[10px] text-slate-400 dark:text-slate-500">
    <?= Security::e(t(Brand::MICROCOPY['export'])) ?> · <?= Security::e(Brand::NAME) ?> ·
    <?= t('Source:') ?> <code>raw_events</code>, <code>daily_site_stats</code>, <code>bot_hits</code> · <?= t('generated') ?> <?= Security::e(gmdate('Y-m-d H:i')) ?> UTC ·
    <?= t('charts are rendered locally with Chart.js (no CDN) and raw numbers always sit next to each chart.') ?>
</p>

<script type="application/json" id="report-chart-data"><?= json_encode($charts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<script src="<?= \From\Core\Asset::url('/assets/vendor/chart.umd.js') ?>"></script>
<script>
    (function () {
        var el = document.getElementById('report-chart-data');
        var exportUrl = <?= json_encode($exportBase . '&format=svg', JSON_UNESCAPED_SLASHES) ?>;
        var fileName = <?= json_encode('from-report-' . $siteDomain . '-' . $period['year'] . '-' . sprintf('%02d', $period['month']) . '.jpg', JSON_UNESCAPED_SLASHES) ?>;
        var jpgBtn = document.getElementById('exportJpgBtn');
        var printBtn = document.getElementById('printBtn');
        var palette = ['#059669', '#0ea5e9', '#8b5cf6', '#f59e0b', '#ef4444', '#14b8a6', '#6366f1', '#64748b'];

        var sheetHtml = function (svg) {
            return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + document.title + '</title>' +
                '<style>@page{size:A4 portrait;margin:0}html,body{margin:0;padding:0;background:#fff}' +
                'img{display:block;width:100%;height:auto}</style></head><body>' +
                '<img alt="Laporan" src="data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg) + '"></body></html>';
        };

        var fetchSheet = function () {
            return fetch(exportUrl, { credentials: 'same-origin' }).then(function (response) {
                if (!response.ok) { throw new Error('HTTP ' + response.status); }
                return response.text();
            });
        };

        if (printBtn) {
            printBtn.addEventListener('click', function () {
                if (printBtn.disabled) { return; }
                var original = printBtn.textContent;
                printBtn.disabled = true;
                printBtn.textContent = <?= json_encode(t('Preparing…')) ?>;
                var done = function () {
                    printBtn.disabled = false;
                    printBtn.textContent = original;
                };
                fetchSheet().then(function (svg) {
                    var frame = document.createElement('iframe');
                    frame.setAttribute('aria-hidden', 'true');
                    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
                    document.body.appendChild(frame);
                    var printed = false;
                    var printOnce = function () {
                        // Satu lembar = satu dialog cetak. Dialog yang sama bisa
                        // terpicu dari onload gambar dan from event load, jadi
                        // dijaga flag + dilepas setelah afterprint.
                        if (printed) { return; }
                        printed = true;
                        try {
                            frame.contentWindow.focus();
                            frame.contentWindow.print();
                        } catch (e) {}
                        done();
                    };
                    var doc = frame.contentWindow.document;
                    doc.open();
                    doc.write(sheetHtml(svg));
                    doc.close();
                    var printDoc = frame.contentDocument || frame.contentWindow.document;
                    var image = printDoc ? printDoc.querySelector('img') : null;
                    if (image && !image.complete) {
                        image.addEventListener('load', function () { setTimeout(printOnce, 60); });
                        image.addEventListener('error', printOnce);
                        // jaring pengaman bila event load tidak pernah datang
                        setTimeout(printOnce, 1500);
                    } else {
                        setTimeout(printOnce, 60);
                    }
                    try {
                        frame.contentWindow.addEventListener('afterprint', function () {
                            setTimeout(function () { frame.remove(); }, 500);
                        });
                    } catch (e) {}
                }).catch(function () {
                    window.open(exportUrl, '_blank');
                    done();
                });
            });
        }

        if (el && window.Chart) {
            var data = JSON.parse(el.textContent);
            var fmt = function (n) { return Number(n || 0).toLocaleString(<?= json_encode(I18n::locale() === 'id' ? 'id-ID' : 'en-US') ?>); };
            var tickColor = '#94a3b8';
            var gridColor = 'rgba(148, 163, 184, 0.22)';

            var narrow = window.matchMedia && window.matchMedia('(max-width: 640px)').matches;
            Chart.defaults.font.family = 'ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif';
            Chart.defaults.font.size = narrow ? 10 : 11;
            Chart.defaults.color = tickColor;
            var shortLabel = function (text) {
                text = String(text);
                if (!narrow || text.length <= 14) { return text; }
                return text.slice(0, 13) + '…';
            };

            Object.keys(data).forEach(function (key) {
                var canvas = document.getElementById('chart-' + key);
                if (!canvas) { return; }
                var cfg = data[key];
                var isPie = cfg.type === 'doughnut';
                var isLine = cfg.type === 'line';
                var dataset = {
                    label: cfg.label,
                    data: cfg.values,
                    backgroundColor: isPie ? palette : (isLine ? 'rgba(5, 150, 105, 0.16)' : 'rgba(5, 150, 105, 0.85)'),
                    borderColor: isPie ? '#ffffff' : '#059669',
                    borderWidth: isPie ? 2 : (isLine ? 2 : 0),
                    borderRadius: isPie ? 0 : 4,
                    hoverBackgroundColor: isPie ? undefined : '#047857',
                    tension: 0.32,
                    fill: isLine,
                    pointRadius: isLine ? 2 : 0,
                    pointHoverRadius: 4,
                    pointBackgroundColor: '#047857',
                    maxBarThickness: 26
                };

                new Chart(canvas.getContext('2d'), {
                    type: cfg.type,
                    data: { labels: cfg.labels, datasets: [dataset] },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        cutout: isPie ? '62%' : undefined,
                        layout: { padding: { top: 4, right: 4, bottom: 0, left: 0 } },
                        plugins: {
                            legend: {
                                display: isPie,
                                position: 'bottom',
                                labels: {
                                    boxWidth: 8,
                                    boxHeight: 8,
                                    usePointStyle: true,
                                    pointStyle: 'circle',
                                    padding: narrow ? 8 : 10,
                                    font: { size: narrow ? 9 : 10 },
                                    generateLabels: function (chart) {
                                        var ds = chart.data.datasets[0];
                                        var values = ds.data || [];
                                        var total = values.reduce(function (a, b) { return a + Number(b || 0); }, 0);
                                        return chart.data.labels.map(function (label, i) {
                                            var value = Number(values[i] || 0);
                                            var pct = total > 0 ? ((value / total) * 100).toFixed(1).replace('.', ',') : '0';
                                            return {
                                                text: shortLabel(label) + ' · ' + fmt(value) + ' (' + pct + '%)',
                                                fillStyle: palette[i % palette.length],
                                                strokeStyle: palette[i % palette.length],
                                                lineWidth: 0,
                                                hidden: false,
                                                index: i
                                            };
                                        });
                                    }
                                }
                            },
                            tooltip: {
                                backgroundColor: 'rgba(15, 23, 42, 0.92)',
                                padding: 8,
                                displayColors: false,
                                callbacks: {
                                    label: function (ctx) {
                                        var value = isPie ? ctx.parsed : ctx.parsed.y;
                                        return (ctx.dataset.label || '') + ': ' + fmt(value);
                                    }
                                }
                            }
                        },
                        scales: isPie ? {} : {
                            x: {
                                grid: { display: false },
                                border: { display: false },
                                ticks: { color: tickColor, font: { size: narrow ? 9 : 10 }, maxRotation: 0, autoSkipPadding: 8, maxTicksLimit: narrow ? 5 : 12 }
                            },
                            y: {
                                beginAtZero: true,
                                border: { display: false },
                                grid: { color: gridColor, drawTicks: false },
                                ticks: { color: tickColor, font: { size: narrow ? 9 : 10 }, precision: 0, maxTicksLimit: narrow ? 5 : 8, callback: function (v) { return fmt(v); } }
                            }
                        }
                    }
                });
            });
        }

        if (jpgBtn) {
            jpgBtn.addEventListener('click', function () {
                var original = jpgBtn.textContent;
                jpgBtn.disabled = true;
                jpgBtn.textContent = <?= json_encode(t('Preparing…')) ?>;
                fetchSheet()
                    .then(function (svg) {
                        var blob = new Blob([svg], { type: 'image/svg+xml;charset=utf-8' });
                        var url = URL.createObjectURL(blob);
                        var image = new Image();
                        image.onload = function () {
                            var scale = 2;
                            var canvas = document.createElement('canvas');
                            canvas.width = Math.round(image.width * scale) || 2480;
                            canvas.height = Math.round(image.height * scale) || 3508;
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
        }
    })();
</script>
