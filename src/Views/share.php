<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\SettingsService;
use From\Services\AnalyticsService;

/** @var array<string, mixed> $share */
/** @var array<string, mixed> $site */
/** @var array<string, mixed> $plan */

$token = (string) ($share['token'] ?? ($share['share']['token'] ?? ''));
$rangeParam = (string) ($_GET['range'] ?? '7d');
$analytics = AnalyticsService::getSiteAnalytics($site, $plan, $rangeParam);
$kpis = $analytics['kpis'];
$trend = $analytics['trend'];
$dims = $analytics['dimensions'];
$showWatermark = !empty($plan['share_watermark']) || !empty($share['share']['watermark_enabled']);

$renderSimpleList = static function (array $items, string $emptyText): void {
    if ($items === []) {
        echo '<div class="py-6 text-center text-xs text-slate-400">' . Security::e($emptyText) . '</div>';
        return;
    }
    $maxHits = max(1, (int) $items[0]['hits']);
    echo '<div class="space-y-2">';
    foreach ($items as $item) {
        $pct = min(100, round(((int) $item['hits'] / $maxHits) * 100));
        echo '<div class="space-y-1"><div class="flex justify-between text-xs"><span class="truncate font-medium text-slate-700 dark:text-slate-200">' . Security::e((string) $item['value']) . '</span><span class="font-semibold tabular-nums">' . number_format((int) $item['hits']) . '</span></div>';
        echo '<div class="h-1.5 w-full rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-full rounded-full bg-emerald-500" style="width:' . $pct . '%"></div></div></div>';
    }
    echo '</div>';
};
?>
<!DOCTYPE html>
<html lang="<?= I18n::htmlLang() ?>" class="h-full">
<head>
    <meta charset="UTF-8">
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="icon" type="image/png" sizes="192x192" href="/favicon-192.png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e(Brand::title(t('Public statistics'))) ?></title>
    <link rel="stylesheet" href="<?= \From\Core\Asset::url('/assets/css/app.css') ?>">
</head>
<body class="min-h-full font-sans antialiased bg-slate-50 text-slate-900 dark:bg-[#0b1210] dark:text-slate-100">
    <?php if ($showWatermark): ?>
        <!-- Watermark Banner (Starter / Premium Share Link per spec) -->
        <div class="bg-emerald-600 text-white dark:bg-emerald-500 dark:text-slate-950 px-4 py-2 text-center text-xs font-medium">
            <a href="/" class="hover:underline">
                Powered by <strong>From</strong> — <?= t('Privacy-first web analytics') ?>
                <span class="opacity-80">&middot; <?= t('Read-only public report (watermark :plan)', ['plan' => (string) $plan['name']]) ?></span>
            </a>
        </div>
    <?php endif; ?>

    <header class="border-b border-slate-200 bg-white dark:border-slate-800 dark:bg-[#0e1614]">
        <div class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-3 px-4 py-4 sm:px-6">
            <div class="flex items-center gap-3">
                <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-600 text-white font-bold">F</span>
                <div>
                    <h1 class="text-base font-bold text-slate-900 dark:text-white"><?= Security::e((string) $site['domain']) ?></h1>
                    <p class="text-xs text-slate-500 dark:text-slate-400"><?= t('Public analytics report (read-only)') ?> &middot; <?= t('Privacy respected') ?></p>
                </div>
            </div>
            <div class="flex items-center gap-2">
            <?php $variant = 'bare'; require __DIR__ . '/partials/lang-switcher.php'; ?>
            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs dark:border-slate-800 dark:bg-slate-900">
                <?php foreach ([ 'today' => t('Today'), '7d' => t('7 days'), '30d' => t('30 days') ] as $rk => $rl): ?>
                    <a href="/share/<?= Security::e($token) ?>?range=<?= $rk ?>"
                       class="rounded-md px-3 py-1.5 font-medium <?= ($analytics['range']['range'] ?? '7d') === $rk ? 'bg-emerald-600 text-white dark:bg-emerald-500 dark:text-slate-950' : 'text-slate-600 dark:text-slate-300' ?>">
                        <?= $rl ?>
                    </a>
                <?php endforeach; ?>
            </div>
            </div>
        </div>
    </header>

    <main class="mx-auto max-w-5xl px-4 py-8 sm:px-6 space-y-6">
        <div class="grid gap-4 sm:grid-cols-3">
            <div class="from-card p-5">
                <div class="text-xs text-slate-500 dark:text-slate-400"><?= t('Unique visitors') ?></div>
                <div class="mt-1.5 text-3xl font-bold tabular-nums"><?= number_format((int) $kpis['unique_visitors']) ?></div>
            </div>
            <div class="from-card p-5">
                <div class="text-xs text-slate-500 dark:text-slate-400"><?= t('Pageviews') ?></div>
                <div class="mt-1.5 text-3xl font-bold tabular-nums"><?= number_format((int) $kpis['pageviews']) ?></div>
            </div>
            <div class="from-card p-5">
                <div class="text-xs text-slate-500 dark:text-slate-400"><?= t('Bounce rate') ?></div>
                <div class="mt-1.5 text-3xl font-bold tabular-nums"><?= number_format((float) $kpis['bounce_rate'], 1) ?>%</div>
            </div>
        </div>

        <div class="from-card p-5">
            <h2 class="text-sm font-semibold mb-4"><?= t('Traffic trend') ?> (<?= Security::e((string) $analytics['range']['from']) ?> → <?= Security::e((string) $analytics['range']['to']) ?>)</h2>
            <div id="shareTrendChart" class="w-full min-w-0 min-h-[200px]" data-empty="<?= Security::e(t('No traffic data in this range.')) ?>"></div>
        </div>

        <div class="grid gap-5 md:grid-cols-2">
            <div class="from-card p-5">
                <h3 class="text-sm font-semibold mb-4"><?= t('Top pages') ?></h3>
                <?php $renderSimpleList($dims['page'] ?? [], t('No page data yet.')); ?>
            </div>
            <div class="from-card p-5">
                <h3 class="text-sm font-semibold mb-4"><?= t('Countries & devices') ?></h3>
                <?php $renderSimpleList($dims['country'] ?? [], t('No country data yet.')); ?>
                <div class="mt-5 pt-4 border-t border-slate-100 dark:border-slate-800">
                    <h4 class="text-xs font-semibold uppercase text-slate-400 mb-3"><?= t('Devices') ?></h4>
                    <?php $renderSimpleList($dims['device'] ?? [], t('No device data yet.')); ?>
                </div>
            </div>
        </div>

        <?php if ($showWatermark): ?>
            <footer class="pt-4 pb-8 text-center text-xs text-slate-500 dark:text-slate-400">
                <span><?= t('Official watermark') ?> <strong>From</strong> — <?= t('privacy-first analytics & monitoring') ?>.</span>
                &middot;
                <a href="/" class="text-emerald-600 hover:underline dark:text-emerald-400"><?= t('Create your own privacy-first analytics') ?> &rarr;</a>
            </footer>
        <?php endif; ?>
    </main>

    <script src="<?= \From\Core\Asset::url('/assets/js/charts.js') ?>"></script>
    <script>
    (function () {
        var trend = <?= json_encode($trend, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        var el = document.getElementById('shareTrendChart');
        if (el && window.FromCharts) window.FromCharts.renderTrendChart(el, trend);
    })();
    </script>
</body>
</html>
