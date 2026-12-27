<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array<string, mixed> $report */
/** @var list<int> $reportYears */
/** @var array<string, mixed> $activeSite */
/** @var array<string, mixed> $plan */

$pct = static function (int $value, int $max): float {
    return $max > 0 ? round(($value / $max) * 100, 1) : 0.0;
};
$num = static fn(int|string $n): string => number_format((int) $n, 0, ',', '.');
$flag = static function (string $code): string {
    $code = strtoupper(preg_replace('/[^A-Za-z]/', '', $code) ?? '');
    if (strlen($code) !== 2 || $code === 'XX') {
        return '🏳️';
    }
    return mb_chr(0x1F1E6 + ord($code[0]) - 65) . mb_chr(0x1F1E6 + ord($code[1]) - 65);
};
$countryName = static function (string $code) use ($flag): string {
    $map = [
        'ID' => 'Indonesia', 'SG' => 'Singapura', 'MY' => 'Malaysia', 'US' => 'Amerika Serikat',
        'GB' => 'Inggris', 'DE' => 'Jerman', 'NL' => 'Belanda', 'JP' => 'Jepang', 'KR' => 'Korea Selatan',
        'CN' => 'Tiongkok', 'IN' => 'India', 'AU' => 'Australia', 'CA' => 'Kanada', 'FR' => 'Prancis',
        'RU' => 'Rusia', 'BR' => 'Brasil', 'TH' => 'Thailand', 'VN' => 'Vietnam', 'PH' => 'Filipina',
        'SA' => 'Arab Saudi', 'AE' => 'UAE', 'TR' => 'Turki', 'ES' => 'Spanyol', 'IT' => 'Italia',
    ];
    $key = strtoupper($code);
    return $flag($key) . ' ' . ($map[$key] ?? ($key === 'XX' ? 'Tidak diketahui' : $key));
};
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
$maxOf = static function (array $rows, string $key): int {
    $max = 0;
    foreach ($rows as $row) {
        $max = max($max, (int) ($row[$key] ?? 0));
    }
    return $max;
};
$period = $report['period'];
$summary = $report['summary'];
?>

<div class="mb-4 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h1 class="text-lg font-bold text-slate-900 dark:text-white">Laporan lengkap — <?= Security::e($period['label']) ?></h1>
        <p class="text-[11px] text-slate-500 dark:text-slate-400">
            <?= Security::e((string) ($activeSite['domain'] ?? 'Domain belum dipilih')) ?> ·
            gaya AWStats · data mentah disimpan <?= (int) $period['retention_days'] ?> hari pada paket ini
        </p>
    </div>
    <form method="get" action="/app/reports" class="flex flex-wrap items-end gap-2">
        <div>
            <label for="report-month" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Bulan</label>
            <select id="report-month" name="month" class="from-input py-1.5 text-xs">
                <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= $m ?>" <?= (int) $period['month'] === $m ? 'selected' : '' ?>><?= Security::e(\From\Services\ReportService::monthLabel($m)) ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div>
            <label for="report-year" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Tahun</label>
            <select id="report-year" name="year" class="from-input py-1.5 text-xs">
                <?php foreach ($reportYears as $year): ?>
                    <option value="<?= (int) $year ?>" <?= (int) $period['year'] === (int) $year ? 'selected' : '' ?>><?= (int) $year ?></option>
                <?php endforeach; ?>
                <?php if (!in_array((int) $period['year'], $reportYears, true)): ?>
                    <option value="<?= (int) $period['year'] ?>" selected><?= (int) $period['year'] ?></option>
                <?php endif; ?>
            </select>
        </div>
        <button type="submit" class="from-btn-primary py-1.5 text-xs">Tampilkan</button>
    </form>
</div>

<!-- Summary -->
<div class="mb-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7">
    <?php
    $kpis = [
        ['Pageview', $num($summary['pageviews']), null],
        ['Visitor unik', $num($summary['unique_visitors']), null],
        ['Sesi', $num($summary['sessions']), null],
        ['Halaman/sesi', (string) $summary['pages_per_session'], null],
        ['Durasi rata-rata', $duration((int) $summary['avg_duration_sec']), null],
        ['404', $num($summary['not_found']), $summary['not_found'] > 0 ? 'text-rose-600 dark:text-rose-400' : null],
        ['Hit bot', $num($summary['bots']), null],
    ];
    foreach ($kpis as $kpi): ?>
        <div class="from-card px-3 py-2">
            <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500"><?= Security::e($kpi[0]) ?></div>
            <div class="text-base font-bold tabular-nums text-slate-900 dark:text-white" style="<?= '' ?>">
                <span class="<?= $kpi[2] !== null ? $kpi[2] : '' ?>"><?= Security::e($kpi[1]) ?></span>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<p class="mb-4 text-[11px] text-slate-500 dark:text-slate-400">
    Kunjungan pertama <?= Security::e((string) $summary['first_seen']) ?> · terakhir <?= Security::e((string) $summary['last_seen']) ?> (UTC)
</p>

<div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">

    <!-- Monthly history -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Monthly history</h2>
        <?php $monthMax = $maxOf($report['monthly_history'], 'pageviews'); ?>
        <table class="w-full text-[11px]">
            <thead>
            <tr class="text-slate-400 dark:text-slate-500">
                <th class="py-1 text-left font-medium">Bulan</th>
                <th class="py-1 text-right font-medium">PV</th>
                <th class="py-1 text-right font-medium">Visitor</th>
                <th class="py-1 pl-2 text-left font-medium" style="width:35%"></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($report['monthly_history'] as $row): ?>
                <tr class="border-t border-slate-100 dark:border-slate-800/70">
                    <td class="py-1 whitespace-nowrap"><?= Security::e((string) $row['label']) ?></td>
                    <td class="py-1 text-right tabular-nums"><?= $num($row['pageviews']) ?></td>
                    <td class="py-1 text-right tabular-nums text-slate-500 dark:text-slate-400"><?= $num($row['visitors']) ?></td>
                    <td class="py-1 pl-2">
                        <div class="h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-emerald-500" style="width: <?= $pct((int) $row['pageviews'], $monthMax) ?>%"></div>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- Days of month -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Days of month</h2>
        <?php $dayMax = $maxOf($report['days_of_month'], 'pageviews'); ?>
        <div class="max-h-56 overflow-y-auto">
            <table class="w-full text-[11px]">
                <thead class="sticky top-0 bg-white dark:bg-[#0e1614]">
                <tr class="text-slate-400 dark:text-slate-500">
                    <th class="py-1 text-left font-medium">Tgl</th>
                    <th class="py-1 text-right font-medium">PV</th>
                    <th class="py-1 text-right font-medium">Visitor</th>
                    <th class="py-1 pl-2 text-left font-medium" style="width:38%"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($report['days_of_month'] as $row): ?>
                    <tr class="border-t border-slate-100 dark:border-slate-800/70 <?= (int) $row['pageviews'] === 0 ? 'text-slate-400 dark:text-slate-600' : '' ?>">
                        <td class="py-0.5 tabular-nums"><?= (int) $row['day'] ?></td>
                        <td class="py-0.5 text-right tabular-nums"><?= $num($row['pageviews']) ?></td>
                        <td class="py-0.5 text-right tabular-nums"><?= $num($row['visitors']) ?></td>
                        <td class="py-0.5 pl-2">
                            <div class="h-1 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                                <div class="h-full rounded-full bg-emerald-500/80" style="width: <?= $pct((int) $row['pageviews'], $dayMax) ?>%"></div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Days of week -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Days of week</h2>
        <?php $dowMax = $maxOf($report['days_of_week'], 'pageviews'); ?>
        <table class="w-full text-[11px]">
            <tbody>
            <?php foreach ($report['days_of_week'] as $row): ?>
                <tr class="border-t border-slate-100 first:border-t-0 dark:border-slate-800/70">
                    <td class="py-1 w-16"><?= Security::e((string) $row['weekday']) ?></td>
                    <td class="py-1 pl-2">
                        <div class="h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-sky-500" style="width: <?= $pct((int) $row['pageviews'], $dowMax) ?>%"></div>
                        </div>
                    </td>
                    <td class="py-1 pl-2 text-right tabular-nums w-14"><?= $num($row['pageviews']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- Hours -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Hours (UTC)</h2>
        <?php $hourMax = $maxOf($report['hours'], 'pageviews'); ?>
        <div class="flex h-20 items-end gap-[2px]">
            <?php foreach ($report['hours'] as $row): ?>
                <?php $h = (int) round($pct((int) $row['pageviews'], $hourMax) * 0.8); ?>
                <div class="group relative flex-1 rounded-t bg-emerald-500/70 hover:bg-emerald-500" style="height: <?= max(2, $h) ?>%"
                     title="<?= sprintf('%02d:00 — %s pageview', (int) $row['hour'], $num($row['pageviews'])) ?>"></div>
            <?php endforeach; ?>
        </div>
        <div class="mt-1 flex justify-between text-[9px] text-slate-400 dark:text-slate-500">
            <span>00</span><span>06</span><span>12</span><span>18</span><span>23</span>
        </div>
    </section>

    <!-- Locales -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Locales (TOP <?= \From\Services\ReportService::TOP ?>)</h2>
        <?php $locMax = $maxOf($report['locales'], 'hits'); ?>
        <div class="max-h-56 overflow-y-auto">
            <table class="w-full text-[11px]">
                <thead class="sticky top-0 bg-white dark:bg-[#0e1614]">
                <tr class="text-slate-400 dark:text-slate-500">
                    <th class="py-1 text-left font-medium">Negara</th>
                    <th class="py-1 text-right font-medium">Hit</th>
                    <th class="py-1 text-right font-medium">Visitor</th>
                </tr>
                </thead>
                <tbody>
                <?php if ($report['locales'] === []): ?>
                    <tr><td colspan="3" class="py-4 text-center text-slate-400">Belum ada data.</td></tr>
                <?php endif; ?>
                <?php foreach ($report['locales'] as $row): ?>
                    <tr class="border-t border-slate-100 dark:border-slate-800/70">
                        <td class="py-0.5 whitespace-nowrap"><?= Security::e($countryName((string) $row['code'])) ?></td>
                        <td class="py-0.5 text-right tabular-nums"><?= $num($row['hits']) ?></td>
                        <td class="py-0.5 text-right tabular-nums text-slate-500 dark:text-slate-400"><?= $num($row['visitors']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Hosts -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Hosts (TOP <?= \From\Services\ReportService::TOP ?>)</h2>
        <p class="mb-1.5 text-[10px] text-slate-400 dark:text-slate-500">IP mentah tidak disimpan — dikelompokkan lewat visitor hash harian (rotasi tiap hari).</p>
        <div class="max-h-52 overflow-y-auto">
            <table class="w-full text-[11px]">
                <tbody>
                <?php if ($report['hosts'] === []): ?>
                    <tr><td class="py-3 text-center text-slate-400"><?= empty($report['plan_gates']['hosts']) ? 'Tersedia mulai paket Starter.' : 'Belum ada data.' ?></td></tr>
                <?php endif; ?>
                <?php foreach ($report['hosts'] as $row): ?>
                    <tr class="border-t border-slate-100 dark:border-slate-800/70">
                        <td class="py-0.5 font-mono text-[10px] text-slate-500 dark:text-slate-400"><?= Security::e(substr((string) $row['visitor_hash'], 0, 12)) ?>…</td>
                        <td class="py-0.5 text-right tabular-nums"><?= $num($row['hits']) ?></td>
                        <td class="py-0.5 text-right tabular-nums text-slate-500 dark:text-slate-400"><?= $num($row['sessions']) ?> sesi</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Authenticated users -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Authenticated users (TOP 10)</h2>
        <div class="rounded-lg bg-slate-50 px-3 py-3 text-[11px] text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
            Tidak tersedia secara desain: From tidak pernah menerima atau menyimpan identitas login pengunjung
            (tanpa cookie pihak pertama lintas situs, tanpa user ID). Ini bagian dari Invariant #1 — privasi pengunjung situs Anda.
        </div>
    </section>

    <!-- Robots -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Robots / spiders (TOP <?= \From\Services\ReportService::TOP ?>)</h2>
        <div class="max-h-52 overflow-y-auto">
            <table class="w-full text-[11px]">
                <tbody>
                <?php if ($report['robots'] === []): ?>
                    <tr><td class="py-3 text-center text-slate-400">Belum ada kunjungan bot yang tercatat.</td></tr>
                <?php endif; ?>
                <?php foreach ($report['robots'] as $row): ?>
                    <tr class="border-t border-slate-100 dark:border-slate-800/70">
                        <td class="py-0.5"><?= Security::e((string) $row['bot_name']) ?></td>
                        <td class="py-0.5 text-right tabular-nums"><?= $num($row['hits']) ?></td>
                        <td class="py-0.5 text-right text-slate-500 dark:text-slate-400"><?= $num($row['pages']) ?> URL</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Visit duration -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Visit duration</h2>
        <table class="w-full text-[11px]">
            <tbody>
            <?php foreach ($report['durations'] as $row): ?>
                <tr class="border-t border-slate-100 first:border-t-0 dark:border-slate-800/70">
                    <td class="py-1 w-24 whitespace-nowrap"><?= Security::e((string) $row['label']) ?></td>
                    <td class="py-1 pl-2">
                        <div class="h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-violet-500" style="width: <?= (float) $row['percent'] ?>%"></div>
                        </div>
                    </td>
                    <td class="py-1 pl-2 text-right tabular-nums w-16"><?= $num($row['sessions']) ?> (<?= (float) $row['percent'] ?>%)</td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- Pages URL -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Pages-URL (TOP <?= \From\Services\ReportService::TOP ?>)</h2>
        <div class="max-h-56 overflow-y-auto">
            <table class="w-full text-[11px]">
                <tbody>
                <?php if ($report['pages_url'] === []): ?>
                    <tr><td class="py-3 text-center text-slate-400">Belum ada data.</td></tr>
                <?php endif; ?>
                <?php foreach ($report['pages_url'] as $row): ?>
                    <tr class="border-t border-slate-100 dark:border-slate-800/70">
                        <td class="py-0.5 truncate max-w-[16rem]" title="<?= Security::e((string) $row['path']) ?>"><?= Security::e((string) $row['path']) ?></td>
                        <td class="py-0.5 text-right tabular-nums w-14"><?= $num($row['hits']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- File type -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">File type</h2>
        <?php $fileMax = $maxOf($report['file_types'], 'hits'); ?>
        <table class="w-full text-[11px]">
            <tbody>
            <?php if ($report['file_types'] === []): ?>
                <tr><td class="py-3 text-center text-slate-400">Belum ada data.</td></tr>
            <?php endif; ?>
            <?php foreach ($report['file_types'] as $row): ?>
                <tr class="border-t border-slate-100 first:border-t-0 dark:border-slate-800/70">
                    <td class="py-0.5 font-mono">.<?= Security::e((string) $row['type']) ?></td>
                    <td class="py-0.5 pl-2">
                        <div class="h-1 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-amber-500" style="width: <?= $pct((int) $row['hits'], $fileMax) ?>%"></div>
                        </div>
                    </td>
                    <td class="py-0.5 pl-2 text-right tabular-nums w-14"><?= $num($row['hits']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- Downloads -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Downloads (TOP <?= \From\Services\ReportService::TOP ?>)</h2>
        <div class="max-h-44 overflow-y-auto">
            <table class="w-full text-[11px]">
                <tbody>
                <?php if ($report['downloads'] === []): ?>
                    <tr><td class="py-3 text-center text-slate-400"><?= empty($report['plan_gates']['downloads']) ? 'Tersedia mulai paket Starter.' : 'Tidak ada berkas yang diunduh.' ?></td></tr>
                <?php endif; ?>
                <?php foreach ($report['downloads'] as $row): ?>
                    <tr class="border-t border-slate-100 dark:border-slate-800/70">
                        <td class="py-0.5 truncate max-w-[15rem]" title="<?= Security::e((string) $row['path']) ?>"><?= Security::e((string) $row['path']) ?></td>
                        <td class="py-0.5 text-right tabular-nums w-12"><?= $num($row['hits']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Operating systems -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Operating systems</h2>
        <?php $osMax = $maxOf($report['os'], 'hits'); ?>
        <table class="w-full text-[11px]">
            <tbody>
            <?php if ($report['os'] === []): ?>
                <tr><td class="py-3 text-center text-slate-400">Belum ada data.</td></tr>
            <?php endif; ?>
            <?php foreach ($report['os'] as $row): ?>
                <tr class="border-t border-slate-100 first:border-t-0 dark:border-slate-800/70">
                    <td class="py-0.5"><?= Security::e((string) $row['label']) ?></td>
                    <td class="py-0.5 pl-2">
                        <div class="h-1 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-emerald-500" style="width: <?= $pct((int) $row['hits'], $osMax) ?>%"></div>
                        </div>
                    </td>
                    <td class="py-0.5 pl-2 text-right tabular-nums w-14"><?= $num($row['hits']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- Browsers -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Browsers</h2>
        <?php $brMax = $maxOf($report['browsers'], 'hits'); ?>
        <table class="w-full text-[11px]">
            <tbody>
            <?php if ($report['browsers'] === []): ?>
                <tr><td class="py-3 text-center text-slate-400">Belum ada data.</td></tr>
            <?php endif; ?>
            <?php foreach ($report['browsers'] as $row): ?>
                <tr class="border-t border-slate-100 first:border-t-0 dark:border-slate-800/70">
                    <td class="py-0.5"><?= Security::e((string) $row['label']) ?></td>
                    <td class="py-0.5 pl-2">
                        <div class="h-1 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-sky-500" style="width: <?= $pct((int) $row['hits'], $brMax) ?>%"></div>
                        </div>
                    </td>
                    <td class="py-0.5 pl-2 text-right tabular-nums w-14"><?= $num($row['hits']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- Connect from -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Connect to site from</h2>
        <?php $refMax = $maxOf($report['connect_from'], 'hits'); ?>
        <table class="w-full text-[11px]">
            <tbody>
            <?php if ($report['connect_from'] === []): ?>
                <tr><td class="py-3 text-center text-slate-400">Belum ada data.</td></tr>
            <?php endif; ?>
            <?php foreach ($report['connect_from'] as $row): ?>
                <tr class="border-t border-slate-100 first:border-t-0 dark:border-slate-800/70">
                    <td class="py-0.5 truncate max-w-[13rem]"><?= Security::e((string) $row['label']) ?></td>
                    <td class="py-0.5 pl-2">
                        <div class="h-1 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-indigo-500" style="width: <?= $pct((int) $row['hits'], $refMax) ?>%"></div>
                        </div>
                    </td>
                    <td class="py-0.5 pl-2 text-right tabular-nums w-14"><?= $num($row['hits']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- Search keyphrases -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Search keyphrases (TOP <?= \From\Services\ReportService::TOP ?>)</h2>
        <div class="max-h-44 overflow-y-auto">
            <table class="w-full text-[11px]">
                <tbody>
                <?php if ($report['search_keyphrases'] === []): ?>
                    <tr><td class="py-3 text-center text-slate-400"><?= empty($report['plan_gates']['search']) ? 'Tersedia mulai paket Starter.' : 'Belum ada kunjungan dari mesin pencari.' ?></td></tr>
                <?php endif; ?>
                <?php foreach ($report['search_keyphrases'] as $row): ?>
                    <tr class="border-t border-slate-100 dark:border-slate-800/70">
                        <td class="py-0.5 truncate max-w-[14rem]"><?= Security::e((string) $row['phrase']) ?></td>
                        <td class="py-0.5 text-right text-[10px] uppercase text-slate-400 dark:text-slate-500 w-14"><?= Security::e((string) ($row['engine'] ?? '')) ?></td>
                        <td class="py-0.5 text-right tabular-nums w-10"><?= $num($row['hits']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Search keywords -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Search keywords (TOP <?= \From\Services\ReportService::TOP ?>)</h2>
        <?php if ($report['search_keywords'] === []): ?>
            <p class="py-3 text-center text-[11px] text-slate-400">
                <?= empty($report['plan_gates']['search']) ? 'Tersedia mulai paket Starter.' : 'Belum ada kata kunci.' ?>
            </p>
        <?php else: ?>
            <div class="flex flex-wrap gap-1">
                <?php foreach ($report['search_keywords'] as $row): ?>
                    <span class="from-badge bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                        <?= Security::e((string) $row['keyword']) ?>
                        <span class="text-slate-400 dark:text-slate-500"><?= $num($row['hits']) ?></span>
                    </span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- HTTP status -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">HTTP status codes</h2>
        <table class="w-full text-[11px]">
            <tbody>
            <?php if ($report['http_status'] === []): ?>
                <tr><td class="py-3 text-center text-slate-400">Belum ada data.</td></tr>
            <?php endif; ?>
            <?php foreach ($report['http_status'] as $row): ?>
                <tr class="border-t border-slate-100 first:border-t-0 dark:border-slate-800/70">
                    <td class="py-1"><?= Security::e((string) $row['label']) ?></td>
                    <td class="py-1 text-right tabular-nums"><?= $num($row['hits']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- Devices -->
    <section class="from-card p-3">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Devices</h2>
        <?php $devMax = $maxOf($report['devices'], 'hits'); ?>
        <table class="w-full text-[11px]">
            <tbody>
            <?php if ($report['devices'] === []): ?>
                <tr><td class="py-3 text-center text-slate-400">Belum ada data.</td></tr>
            <?php endif; ?>
            <?php foreach ($report['devices'] as $row): ?>
                <tr class="border-t border-slate-100 first:border-t-0 dark:border-slate-800/70">
                    <td class="py-0.5 capitalize"><?= Security::e((string) $row['label']) ?></td>
                    <td class="py-0.5 pl-2">
                        <div class="h-1 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-teal-500" style="width: <?= $pct((int) $row['hits'], $devMax) ?>%"></div>
                        </div>
                    </td>
                    <td class="py-0.5 pl-2 text-right tabular-nums w-14"><?= $num($row['hits']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
</div>

<p class="mt-4 text-[11px] text-slate-400 dark:text-slate-500">
    Sumber data: <code>raw_events</code>, <code>daily_site_stats</code>, dan <code>bot_hits</code> milik instalasi ini.
    Host &amp; authenticated users mengikuti kebijakan privasi From: tidak ada IP mentah maupun identitas pengunjung.
</p>
