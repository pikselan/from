<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\NotificationService;
use From\Services\SettingsService;

/** @var array<string, mixed> $user */
/** @var list<array<string, mixed>> $sites */
/** @var ?array<string, mixed> $activeSite */
/** @var string $activeNav */
/** @var string $pageTitle */
/** @var string $pageContent */

$tenantUser = $user['tenant_user'] ?? $user;
$billing = $user['billing'] ?? ['plan' => \From\Core\Config::plan('free'), 'subscription' => [], 'usage' => []];
$plan = $billing['plan'];
$sub = $billing['subscription'];
$usage = $billing['usage'];
$ownerId = (int) ($user['tenant_owner_id'] ?? $user['id']);
$unreadCount = NotificationService::unreadCount($ownerId);
$csrfToken = Security::csrfToken();
$usagePct = ((int) ($usage['quota_limit'] ?? 10000)) > 0
    ? min(100, round(((int) ($usage['pageviews_count'] ?? 0) / (int) $usage['quota_limit']) * 100, 1))
    : 0;
$appUrl = SettingsService::appUrl();
$appName = SettingsService::appName();
$selfExcluded = (int) ($user['self_excluded'] ?? 0) === 1;
$siteIdParam = $activeSite !== null ? (int) $activeSite['id'] : 0;

$navItems = [
    'analytics' => ['label' => t('Web Analytics'), 'href' => '/app', 'icon' => 'chart'],
    'seo' => ['label' => t('SEO Diagnostic Lite'), 'href' => '/app/seo', 'icon' => 'search'],
    'security' => ['label' => t('Security & TLS Hygiene'), 'href' => '/app/security', 'icon' => 'shield'],
    'uptime' => ['label' => t('Uptime & Latency Monitoring'), 'href' => '/app/uptime', 'icon' => 'activity'],
    'reports' => ['label' => t('Automated Reporting'), 'href' => '/app/reports', 'icon' => 'report'],
    'growth' => ['label' => t('Growth & Alerts'), 'href' => '/app/growth', 'icon' => 'chart'],
    'sites' => ['label' => t('Domains & Snippet'), 'href' => '/app/sites', 'icon' => 'globe'],
    'billing' => ['label' => t('Billing & Quota'), 'href' => '/app/billing', 'icon' => 'card'],
    'settings' => ['label' => t('Settings & Team'), 'href' => '/app/settings', 'icon' => 'settings'],
];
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
    <title><?= Security::e(Brand::title($pageTitle)) ?></title>
    <meta name="description" content="<?= Security::e(Brand::metaDescription()) ?>">
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('from_theme');
                if (saved === 'dark' || (!saved && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body class="h-full font-sans antialiased" data-csrf="<?= Security::e($csrfToken) ?>" data-site-id="<?= $siteIdParam ?>" data-self-excluded="<?= $selfExcluded ? '1' : '0' ?>">
<div class="flex min-h-full">
    <!-- Mobile Sidebar Backdrop -->
    <div id="sidebarBackdrop" class="fixed inset-0 z-30 hidden bg-slate-900/50 backdrop-blur-sm lg:hidden"></div>

    <!-- Left Sidebar -->
    <aside id="appSidebar" class="fixed inset-y-0 left-0 z-40 flex h-full w-64 -translate-x-full flex-col overflow-hidden border-r border-slate-200 bg-white transition-transform duration-200 dark:border-slate-800 dark:bg-[#0e1614] lg:sticky lg:top-0 lg:h-screen lg:translate-x-0">
        <!-- Brand -->
        <div class="flex h-16 items-center justify-between px-5 border-b border-slate-100 dark:border-slate-800/80">
            <a href="/app" class="flex items-center gap-2.5 group">
                <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-600 text-white shadow-sm dark:bg-emerald-500 dark:text-slate-950 font-bold text-base">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 19V5h14M4 12h10" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
                <div class="leading-tight">
                    <div class="text-base font-bold tracking-tight text-slate-900 dark:text-white"><?= Security::e($appName) ?></div>
                    <div class="text-[10px] font-medium leading-tight text-slate-400 dark:text-slate-500">Web Analytics &amp; Monitoring</div>
                    <div class="text-[10px] font-medium uppercase tracking-wider text-emerald-600 dark:text-emerald-400">Privacy Analytics</div>
                </div>
            </a>
            <button id="sidebarCloseBtn" type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800 lg:hidden" aria-label="<?= Security::e(t('Close menu')) ?>">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <!-- Site Switcher -->
        <div class="px-3.5 pt-3.5 pb-2">
            <div class="flex items-center justify-between mb-1.5 px-1">
                <label for="sidebarSiteSelect" class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500"><?= t('Active domain') ?></label>
                <a href="/app/sites?new=1" class="text-[11px] font-medium text-emerald-600 hover:text-emerald-700 dark:text-emerald-400">+ <?= t('Add') ?></a>
            </div>
            <?php if ($sites !== []): ?>
                <select id="sidebarSiteSelect" class="from-input py-1.5 text-xs font-medium">
                    <?php foreach ($sites as $s): ?>
                        <option value="<?= (int) $s['id'] ?>" <?= ($activeSite !== null && (int) $activeSite['id'] === (int) $s['id']) ? 'selected' : '' ?>>
                            <?= Security::e($s['domain']) ?><?= !empty($s['is_locked']) ? ' [' . t('Locked') . ']' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($activeSite !== null): ?>
                    <div class="mt-1.5 flex items-center justify-between px-1 text-[11px] text-slate-500 dark:text-slate-400">
                        <span class="truncate">TZ: <?= Security::e((string) $activeSite['timezone']) ?></span>
                        <?php if (!empty($activeSite['is_locked'])): ?>
                            <span class="from-badge bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300"><?= t('Locked') ?></span>
                        <?php else: ?>
                            <span class="inline-flex items-center gap-1 text-emerald-600 dark:text-emerald-400">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span> <?= t('Active') ?>
                            </span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <a href="/app/sites?new=1" class="flex items-center justify-center gap-1.5 rounded-lg border border-dashed border-emerald-400/70 bg-emerald-50/60 px-3 py-2 text-xs font-medium text-emerald-700 hover:bg-emerald-50 dark:border-emerald-700 dark:bg-emerald-950/30 dark:text-emerald-300">
                    + <?= t('Register your first domain') ?>
                </a>
            <?php endif; ?>
        </div>

        <!-- Main Navigation -->
        <nav class="min-h-0 flex-1 space-y-1 overflow-y-auto px-3 py-2">
            <?php foreach ($navItems as $key => $item): ?>
                <?php $isCurrent = $activeNav === $key; ?>
                <a href="<?= Security::e($item['href']) ?>" class="group flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition <?= $isCurrent ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800/70 dark:hover:text-white' ?>">
                    <?php if ($item['icon'] === 'report'): ?>
                        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 17v-6m3 6V7m3 10v-3M5 20h14a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v14a1 1 0 001 1z"/></svg>
                    <?php elseif ($item['icon'] === 'chart'): ?>
                        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                    <?php elseif ($item['icon'] === 'search'): ?>
                        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                    <?php elseif ($item['icon'] === 'shield'): ?>
                        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                    <?php elseif ($item['icon'] === 'activity'): ?>
                        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    <?php elseif ($item['icon'] === 'globe'): ?>
                        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"/></svg>
                    <?php elseif ($item['icon'] === 'card'): ?>
                        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
                    <?php else: ?>
                        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    <?php endif; ?>
                    <span><?= Security::e($item['label']) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

            <!-- Language Switcher -->
            <div class="flex items-center justify-between rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-[11px] font-medium dark:border-slate-800 dark:bg-slate-900">
                <span class="text-slate-500 dark:text-slate-400"><?= t('Language') ?></span>
                <span class="inline-flex overflow-hidden rounded-md border border-slate-200 dark:border-slate-700">
                    <?php foreach (I18n::SUPPORTED as $locale): ?>
                        <a href="<?= Security::e(I18n::switchUrl($locale)) ?>"
                           lang="<?= Security::e($locale) ?>"
                           class="px-2 py-0.5 <?= I18n::is($locale) ? 'bg-emerald-600 text-white dark:bg-emerald-500 dark:text-slate-950' : 'text-slate-600 hover:bg-slate-50 dark:text-slate-300 dark:hover:bg-slate-800' ?>"><?= Security::e(I18n::shortLabel($locale)) ?></a>
                    <?php endforeach; ?>
                </span>
            </div>

            <!-- Quota Summary & Self-Exclusion Quick Toggle -->
        <div class="shrink-0 border-t border-slate-100 p-3.5 space-y-3 dark:border-slate-800/80">
            <!-- Plan & Quota Mini Progress -->
            <div class="rounded-lg bg-slate-50 p-3 dark:bg-slate-900/70 border border-slate-200/70 dark:border-slate-800">
                <div class="flex items-center justify-between text-xs mb-1.5">
                    <span class="font-semibold text-slate-800 dark:text-slate-200"><?= t('Plan') ?> <?= Security::e((string) $plan['name']) ?></span>
                    <a href="/app/billing" class="font-medium text-emerald-600 hover:underline dark:text-emerald-400"><?= t('Manage') ?></a>
                </div>
                <div class="h-1.5 w-full overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700">
                    <div class="h-full rounded-full <?= $usagePct >= 100 ? 'bg-rose-500' : ($usagePct >= 80 ? 'bg-amber-500' : 'bg-emerald-500') ?>" style="width: <?= min(100, max(2, (float) $usagePct)) ?>%"></div>
                </div>
                <div class="mt-1.5 flex items-center justify-between text-[11px] text-slate-500 dark:text-slate-400 tabular-nums">
                    <span><?= number_format((int) ($usage['pageviews_count'] ?? 0), 0, ',', '.') ?> / <?= number_format((int) ($usage['quota_limit'] ?? 10000), 0, ',', '.') ?> pv</span>
                    <span><?= $usagePct ?>%</span>
                </div>
            </div>

            <!-- Self-Exclusion Quick Toggle -->
            <button id="selfExcludeToggleBtn" type="button" class="flex w-full items-center justify-between rounded-lg border px-3 py-2 text-xs font-medium transition <?= $selfExcluded ? 'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-300' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400' ?>">
                <span class="flex items-center gap-2">
                    <span class="h-2 w-2 rounded-full <?= $selfExcluded ? 'bg-amber-500' : 'bg-slate-300 dark:bg-slate-600' ?>"></span>
                    <span id="selfExcludeLabel"><?= $selfExcluded ? t('Exclude my visits: ON') : t('Exclude my visits: OFF') ?></span>
                </span>
            </button>

            <!-- User Footer -->
            <div class="flex items-center justify-between pt-1">
                <div class="min-w-0">
                    <div class="truncate text-xs font-semibold text-slate-800 dark:text-slate-200"><?= Security::e((string) $user['name']) ?></div>
                    <div class="truncate text-[11px] text-slate-500 dark:text-slate-400"><?= Security::e((string) $user['email']) ?></div>
                </div>
                <form method="POST" action="/logout">
                    <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                    <button type="submit" title="<?= Security::e(t('Sign out')) ?>" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100 hover:text-rose-600 dark:hover:bg-slate-800">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                    </button>
                </form>
            </div>
        </div>
    </aside>

    <!-- Main Workspace -->
    <div class="flex flex-1 flex-col min-w-0">
        <!-- Top Header -->
        <header id="appHeader" class="sticky top-0 z-20 flex h-16 items-center justify-between gap-4 border-b border-slate-200 bg-white/90 px-4 backdrop-blur sm:px-6 dark:border-slate-800 dark:bg-[#0e1614]/90">
            <div class="flex items-center gap-3 min-w-0">
                <button id="sidebarOpenBtn" type="button" class="rounded-lg p-2 text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 lg:hidden" aria-label="<?= Security::e(t('Open menu')) ?>">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
                <div class="min-w-0">
                    <h1 class="truncate text-lg font-bold tracking-tight text-slate-900 dark:text-white"><?= Security::e($pageTitle) ?></h1>
                    <?php if ($activeSite !== null): ?>
                        <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                            <?= Security::e((string) $activeSite['domain']) ?>
                            &middot; <span class="font-mono text-[11px]"><?= Security::e((string) $activeSite['site_key']) ?></span>
                        </p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="flex items-center gap-2 sm:gap-3">
                <?php if ($activeSite !== null): ?>
                    <div id="headerRealtimePill" class="hidden items-center gap-2 rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 text-xs font-medium text-emerald-800 sm:inline-flex dark:border-emerald-800/70 dark:bg-emerald-950/50 dark:text-emerald-300">
                        <span class="relative flex h-2 w-2">
                            <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75"></span>
                            <span class="relative inline-flex h-2 w-2 rounded-full bg-emerald-500"></span>
                        </span>
                        <span><strong id="headerRealtimeCount" class="tabular-nums">0</strong> <?= t('active (5m)') ?></span>
                    </div>
                <?php endif; ?>

                <a href="/demo" target="_blank" class="hidden sm:inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800">
                    <span><?= t('Live demo page') ?></span>
                    <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                </a>

                <!-- Language Switcher -->
                <div class="inline-flex overflow-hidden rounded-lg border border-slate-200 bg-white text-[11px] font-semibold dark:border-slate-700 dark:bg-slate-900" role="group" aria-label="<?= Security::e(t('Language')) ?>">
                    <?php foreach (I18n::SUPPORTED as $locale): ?>
                        <a href="<?= Security::e(I18n::switchUrl($locale)) ?>" lang="<?= Security::e($locale) ?>"
                           class="px-2.5 py-1.5 <?= I18n::is($locale) ? 'bg-emerald-600 text-white dark:bg-emerald-500 dark:text-slate-950' : 'text-slate-600 hover:bg-slate-50 dark:text-slate-300 dark:hover:bg-slate-800' ?>"><?= Security::e(I18n::shortLabel($locale)) ?></a>
                    <?php endforeach; ?>
                </div>

                <!-- Theme Toggle -->
                <button id="themeToggleBtn" type="button" title="<?= Security::e(t('Toggle light / dark mode')) ?>" class="rounded-lg border border-slate-200 bg-white p-2 text-slate-600 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800">
                    <svg class="h-4 w-4 hidden dark:block" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                    <svg class="h-4 w-4 block dark:hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
                </button>

                <!-- Notification Bell -->
                <div class="relative">
                    <button id="notifBellBtn" type="button" class="relative rounded-lg border border-slate-200 bg-white p-2 text-slate-600 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800" aria-label="<?= Security::e(t('Notifications')) ?>">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v1.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                        <?php if ($unreadCount > 0): ?>
                            <span id="notifBadge" class="absolute -right-1 -top-1 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-rose-500 px-1 text-[10px] font-bold text-white"><?= $unreadCount > 9 ? '9+' : $unreadCount ?></span>
                        <?php else: ?>
                            <span id="notifBadge" class="hidden"></span>
                        <?php endif; ?>
                    </button>
                    <div id="notifDropdown" class="absolute right-0 mt-2 hidden w-80 sm:w-96 rounded-xl border border-slate-200 bg-white shadow-xl dark:border-slate-700 dark:bg-[#111917] z-50">
                        <div class="flex items-center justify-between border-b border-slate-100 px-4 py-3 dark:border-slate-800">
                            <span class="text-sm font-semibold text-slate-900 dark:text-white"><?= t('Notifications & alerts') ?></span>
                            <button id="markAllReadBtn" type="button" class="text-xs font-medium text-emerald-600 hover:underline dark:text-emerald-400"><?= t('Mark all read') ?></button>
                        </div>
                        <div id="notifList" class="max-h-80 overflow-y-auto divide-y divide-slate-100 dark:divide-slate-800">
                            <div class="p-4 text-center text-xs text-slate-500"><?= t('Loading notifications...') ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Global System Banners (Quota Grace Period / Paused / Downgrade Pending) -->
        <div class="px-4 pt-4 sm:px-6 space-y-2.5 empty:hidden">
            <?php if (($usage['status'] ?? '') === 'grace'): ?>
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800/80 dark:bg-amber-950/40 dark:text-amber-200">
                    <div>
                        <strong><?= t('Quota grace period active (100% reached):') ?></strong>
                        <?= t('Ingestion keeps running until') ?> <span class="font-mono"><?= Security::e((string) ($usage['grace_ends_at'] ?? '-')) ?> UTC</span> <?= t('UTC before automatic pause. Upgrade now to raise your monthly limit.') ?>
                    </div>
                    <a href="/app/billing" class="from-btn-primary py-1.5 text-xs"><?= t('Upgrade plan') ?></a>
                </div>
            <?php elseif (($usage['status'] ?? '') === 'paused'): ?>
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900 dark:border-rose-800/80 dark:bg-rose-950/40 dark:text-rose-200">
                    <div>
                        <strong><?= t('New ingestion paused:') ?></strong>
                        <?= t('The monthly quota and grace period are exhausted. Historical data stays available, but new events are temporarily rejected.') ?>
                    </div>
                    <a href="/app/billing" class="from-btn-primary py-1.5 text-xs"><?= t('Upgrade & reactivate') ?></a>
                </div>
            <?php endif; ?>

            <?php if (!empty($sub['downgrade_pending_selection'])): ?>
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-indigo-300 bg-indigo-50 px-4 py-3 text-sm text-indigo-900 dark:border-indigo-800/80 dark:bg-indigo-950/40 dark:text-indigo-200">
                    <div>
                        <strong><?= t('Plan adjustment (excess domains locked):') ?></strong>
                        <?= t('Plan') ?> <?= Security::e((string) $plan['name']) ?> <?= t('allows at most :max active domains.', ['max' => (int) $plan['max_domains']]) ?> <?= t('Choose which domains stay active and which are archived.') ?>
                    </div>
                    <a href="/app/billing#downgrade-picker" class="from-btn-secondary py-1.5 text-xs"><?= t('Choose active domains') ?></a>
                </div>
            <?php endif; ?>
        </div>

        <!-- Main Content Area -->
        <main class="flex-1 p-4 sm:p-6 max-w-7xl w-full mx-auto">
            <?= $pageContent ?>
        </main>
    </div>
</div>

<!-- Toast Container -->
<div id="toastContainer" class="fixed bottom-4 right-4 z-50 flex flex-col gap-2 max-w-sm"></div>

<script src="/assets/js/charts.js"></script>
<script src="/assets/js/app.js"></script>
</body>
</html>
