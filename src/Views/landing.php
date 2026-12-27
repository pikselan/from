<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\Config;
use From\Core\I18n;
use From\Core\Security;
use From\Services\SettingsService;

$appName = SettingsService::appName();

$plans = Config::plans();
$isLoggedIn = !empty($currentUser);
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
    <title><?= Security::e(Brand::META_TITLE) ?></title>
    <meta name="description" content="<?= Security::e(Brand::metaDescription()) ?>">
    <meta property="og:title" content="<?= Security::e(Brand::META_TITLE) ?>">
    <meta property="og:description" content="<?= Security::e(Brand::metaDescription()) ?>">
    <meta property="og:type" content="website">
    <script>
        (function () {
            try {
                if (localStorage.getItem('from_theme') === 'dark') document.documentElement.classList.add('dark');
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="<?= \From\Core\Asset::url('/assets/css/app.css') ?>">
</head>
<body class="min-h-full font-sans antialiased bg-slate-50 text-slate-900 dark:bg-[#0b1210] dark:text-slate-100">
    <!-- Top Navigation -->
    <header class="sticky top-0 z-30 border-b border-slate-200/80 bg-white/85 backdrop-blur dark:border-slate-800/80 dark:bg-[#0a100f]/85">
        <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-2 px-4 sm:gap-3 sm:px-6">
            <a href="/" class="flex min-w-0 items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-emerald-600 text-white font-bold shadow-sm dark:bg-emerald-500 dark:text-slate-950">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 19V5h14M4 12h10" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
                <span class="truncate text-base font-bold tracking-tight text-slate-900 sm:text-lg dark:text-white"><?= Security::e($appName) ?></span>
                <span class="from-badge hidden shrink-0 border border-emerald-200/70 bg-emerald-50 text-emerald-700 sm:inline-flex dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">Privacy-First</span>
            </a>

            <nav class="hidden items-center gap-6 text-sm font-medium text-slate-600 lg:flex dark:text-slate-300" aria-label="<?= Security::e(t('Main navigation')) ?>">
                <a href="#fitur" class="hover:text-emerald-600 dark:hover:text-emerald-400"><?= t('Features') ?></a>
                <a href="#privasi" class="hover:text-emerald-600 dark:hover:text-emerald-400"><?= t('Privacy') ?></a>
                <a href="#harga" class="hover:text-emerald-600 dark:hover:text-emerald-400"><?= t('Pricing') ?></a>
                <a href="/demo" class="hover:text-emerald-600 dark:hover:text-emerald-400"><?= t('Snippet demo') ?></a>
            </nav>

            <div class="flex shrink-0 items-center gap-2">
                <!-- Desktop-only controls -->
                <div class="hidden items-center gap-2.5 sm:flex">
                    <?php $variant = 'bare'; require __DIR__ . '/partials/lang-switcher.php'; ?>
                    <button id="landingThemeToggle" type="button" class="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800" aria-label="<?= Security::e(t('Toggle theme')) ?>">
                        <svg class="h-4 w-4 hidden dark:block" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                        <svg class="h-4 w-4 block dark:hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
                    </button>
                    <?php if ($isLoggedIn): ?>
                        <a href="/app" class="from-btn-primary"><?= t('Open dashboard') ?></a>
                    <?php else: ?>
                        <a href="/login" class="from-btn-secondary"><?= t('Sign in') ?></a>
                        <a href="/register" class="from-btn-primary"><?= t('Start free') ?></a>
                    <?php endif; ?>
                </div>

                <!-- Mobile-only CTA + menu button -->
                <?php if (!$isLoggedIn): ?>
                    <a href="/register" class="from-btn-primary whitespace-nowrap px-3 py-1.5 text-xs sm:hidden"><?= t('Start free') ?></a>
                <?php else: ?>
                    <a href="/app" class="from-btn-primary whitespace-nowrap px-3 py-1.5 text-xs sm:hidden"><?= t('Open dashboard') ?></a>
                <?php endif; ?>
                <button id="landingMenuBtn" type="button" class="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-100 lg:hidden dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800" aria-label="<?= Security::e(t('Open menu')) ?>" aria-controls="landingMenu" aria-expanded="false">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
            </div>
        </div>
    </header>

    <!-- Mobile navigation drawer (sidebar) -->
    <div id="landingMenuBackdrop" class="fixed inset-0 z-40 hidden bg-slate-900/50 backdrop-blur-sm lg:hidden"></div>
    <aside id="landingMenu" class="fixed inset-y-0 right-0 z-50 flex w-72 max-w-[85vw] translate-x-full flex-col border-l border-slate-200 bg-white shadow-xl transition-transform duration-200 lg:hidden dark:border-slate-800 dark:bg-[#0e1614]" aria-hidden="true" aria-label="<?= Security::e(t('Main navigation')) ?>">
        <div class="flex h-16 shrink-0 items-center justify-between border-b border-slate-100 px-4 dark:border-slate-800/80">
            <span class="flex items-center gap-2 text-base font-bold text-slate-900 dark:text-white">
                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-emerald-600 text-white dark:bg-emerald-500 dark:text-slate-950">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 19V5h14M4 12h10" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
                <?= Security::e($appName) ?>
            </span>
            <button id="landingMenuCloseBtn" type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800" aria-label="<?= Security::e(t('Close menu')) ?>">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <nav class="min-h-0 flex-1 space-y-1 overflow-y-auto p-3 text-sm font-medium text-slate-700 dark:text-slate-200">
            <a href="#fitur" class="landing-menu-link flex items-center gap-2 rounded-lg px-3 py-2.5 hover:bg-slate-100 dark:hover:bg-slate-800"><?= t('Features') ?></a>
            <a href="#privasi" class="landing-menu-link flex items-center gap-2 rounded-lg px-3 py-2.5 hover:bg-slate-100 dark:hover:bg-slate-800"><?= t('Privacy') ?></a>
            <a href="#harga" class="landing-menu-link flex items-center gap-2 rounded-lg px-3 py-2.5 hover:bg-slate-100 dark:hover:bg-slate-800"><?= t('Pricing') ?></a>
            <a href="/demo" class="landing-menu-link flex items-center gap-2 rounded-lg px-3 py-2.5 hover:bg-slate-100 dark:hover:bg-slate-800"><?= t('Snippet demo') ?></a>
        </nav>

        <div class="shrink-0 space-y-3 border-t border-slate-100 p-4 dark:border-slate-800/80">
            <div class="flex items-center justify-between rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-[11px] font-medium dark:border-slate-800 dark:bg-slate-900">
                <span class="text-slate-500 dark:text-slate-400"><?= t('Language') ?></span>
                <span class="inline-flex overflow-hidden rounded-md border border-slate-200 dark:border-slate-700">
                    <?php foreach (I18n::SUPPORTED as $locale): ?>
                        <a href="<?= Security::e(I18n::switchUrl($locale)) ?>" lang="<?= Security::e($locale) ?>"
                           class="px-2 py-0.5 <?= I18n::is($locale) ? 'bg-emerald-600 text-white dark:bg-emerald-500 dark:text-slate-950' : 'text-slate-600 hover:bg-slate-50 dark:text-slate-300 dark:hover:bg-slate-800' ?>"><?= Security::e(I18n::shortLabel($locale)) ?></a>
                    <?php endforeach; ?>
                </span>
            </div>
            <button id="landingThemeToggleMobile" type="button" class="flex w-full items-center justify-between rounded-lg border border-slate-200 px-3 py-2 text-xs font-medium text-slate-600 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800">
                <span><?= t('Toggle light / dark mode') ?></span>
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
            </button>
            <?php if ($isLoggedIn): ?>
                <a href="/app" class="from-btn-primary w-full"><?= t('Open dashboard') ?></a>
            <?php else: ?>
                <a href="/login" class="from-btn-secondary w-full"><?= t('Sign in') ?></a>
                <a href="/register" class="from-btn-primary w-full"><?= t('Sign up free') ?></a>
            <?php endif; ?>
        </div>
    </aside>

    <!-- Hero Section -->
    <section class="relative overflow-hidden border-b border-slate-200/70 dark:border-slate-800/80">
        <div class="mx-auto grid max-w-6xl gap-12 px-4 py-16 sm:px-6 lg:grid-cols-12 lg:py-24 items-center">
            <div class="lg:col-span-6 space-y-6">
                <div class="inline-flex items-center gap-2 rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300">
                    <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                    <?= Security::e(Brand::PHILOSOPHY) ?><span class="hidden sm:inline"> &middot; <?= t('Privacy-first') ?> &middot; <?= t('Multi-tenant SaaS') ?></span>
                </div>
                <p class="text-xs font-semibold uppercase tracking-[0.22em] text-emerald-600 dark:text-emerald-400"><?= Security::e(Brand::tagline()) ?></p>
                <h1 class="text-4xl font-extrabold tracking-tight text-slate-900 sm:text-5xl dark:text-white leading-[1.1]">
                    <span class="text-emerald-600 dark:text-emerald-400">From</span> — Web Analytics &amp; Monitoring
                </h1>
                <p class="text-base sm:text-lg text-slate-600 dark:text-slate-300 leading-relaxed">
                    <?= t('Privacy-first multi-tenant web analytics, SEO diagnostic lite, security header & TLS hygiene, uptime/latency monitoring, and automated reporting — from raw data to clear reports, without intrusive cookies or stored raw IPs.') ?>
                </p>
                <div class="flex flex-wrap items-center gap-3 pt-2">
                    <?php if ($isLoggedIn): ?>
                        <a href="/app" class="from-btn-primary px-5 py-2.5"><?= t('Open dashboard') ?></a>
                    <?php else: ?>
                        <a href="/register" class="from-btn-primary px-5 py-2.5"><?= t('Sign up free (Rp0/mo)') ?></a>
                        <a href="/login?demo=1" class="from-btn-secondary px-5 py-2.5"><?= t('Try the live demo') ?></a>
                    <?php endif; ?>
                </div>
                <div class="rounded-xl border border-slate-200 bg-slate-900 px-4 py-3 text-xs font-mono text-emerald-300 dark:border-slate-700 overflow-x-auto">
                    &lt;script defer data-site-id="a7f3c912e04b8d21" src="<?= Security::e(rtrim((string) Config::get('app.url'), '/')) ?>/t.js"&gt;&lt;/script&gt;
                </div>
                <div class="flex flex-wrap gap-x-6 gap-y-2 text-xs text-slate-500 dark:text-slate-400">
                    <span>&#10003; <?= t('Rotating daily IP hash (SHA-256)') ?></span>
                    <span>&#10003; <?= t('Fast roll-up storage') ?></span>
                    <span>&#10003; <?= t('Strict SSRF protection') ?></span>
                </div>
            </div>

            <!-- Live Preview Mockup Card -->
            <div class="lg:col-span-6">
                <div class="from-card p-5 sm:p-6 shadow-xl border-slate-200/80 dark:border-slate-800">
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-4 border-b border-slate-100 dark:border-slate-800">
                        <div class="flex items-center gap-2">
                            <span class="h-3 w-3 rounded-full bg-rose-400"></span>
                            <span class="h-3 w-3 rounded-full bg-amber-400"></span>
                            <span class="h-3 w-3 rounded-full bg-emerald-400"></span>
                            <span class="ml-2 text-xs font-mono text-slate-500">tokohstudio.id</span>
                        </div>
                        <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span> 14 aktif (5m)
                        </span>
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 py-4">
                        <div class="rounded-lg bg-slate-50 p-3 dark:bg-slate-900/70">
                            <div class="text-[11px] text-slate-500">Visitors</div>
                            <div class="text-xl font-bold tabular-nums">8.492</div>
                            <div class="text-[11px] font-medium text-emerald-600">+18,4%</div>
                        </div>
                        <div class="rounded-lg bg-slate-50 p-3 dark:bg-slate-900/70">
                            <div class="text-[11px] text-slate-500">Pageviews</div>
                            <div class="text-xl font-bold tabular-nums">24.180</div>
                            <div class="text-[11px] font-medium text-emerald-600">+12,1%</div>
                        </div>
                        <div class="rounded-lg bg-slate-50 p-3 dark:bg-slate-900/70">
                            <div class="text-[11px] text-slate-500">Security</div>
                            <div class="text-xl font-bold text-emerald-600">A <span class="text-xs font-normal text-slate-400">95/100</span></div>
                            <div class="text-[11px] text-slate-500"><?= t('TLS 78 days') ?></div>
                        </div>
                        <div class="rounded-lg bg-slate-50 p-3 dark:bg-slate-900/70">
                            <div class="text-[11px] text-slate-500">Uptime 30d</div>
                            <div class="text-xl font-bold text-emerald-600">99.98%</div>
                            <div class="text-[11px] text-slate-500">142ms TTFB</div>
                        </div>
                    </div>
                    <div class="h-40 w-full">
                        <svg viewBox="0 0 520 150" class="h-full w-full overflow-visible">
                            <defs>
                                <linearGradient id="heroGrad" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stop-color="#10b981" stop-opacity="0.35"/>
                                    <stop offset="100%" stop-color="#10b981" stop-opacity="0.0"/>
                                </linearGradient>
                            </defs>
                            <line x1="0" y1="35" x2="520" y2="35" stroke="currentColor" class="text-slate-200 dark:text-slate-800" stroke-dasharray="3 3"/>
                            <line x1="0" y1="75" x2="520" y2="75" stroke="currentColor" class="text-slate-200 dark:text-slate-800" stroke-dasharray="3 3"/>
                            <line x1="0" y1="115" x2="520" y2="115" stroke="currentColor" class="text-slate-200 dark:text-slate-800" stroke-dasharray="3 3"/>
                            <path d="M0,118 Q40,105 80,108 T160,86 T240,94 T320,54 T400,62 T480,26 L520,32 L520,145 L0,145 Z" fill="url(#heroGrad)"/>
                            <path d="M0,118 Q40,105 80,108 T160,86 T240,94 T320,54 T400,62 T480,26 L520,32" fill="none" stroke="#10b981" stroke-width="2.5" stroke-linecap="round"/>
                            <path d="M0,132 Q45,125 90,126 T180,110 T270,116 T360,88 T450,74 T520,70" fill="none" stroke="#6366f1" stroke-width="2" stroke-dasharray="4 3" stroke-linecap="round"/>
                        </svg>
                    </div>
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-slate-100 dark:border-slate-800 text-xs text-slate-500">
                        <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-emerald-500"></span> Pageviews</span>
                        <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-indigo-500"></span> Unique Visitors</span>
                        <span class="font-medium text-slate-700 dark:text-slate-300"><?= t('SEO 92/100') ?> &middot; <?= t('0 active incidents') ?></span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- 4 Pillars -->
    <section id="fitur" class="mx-auto max-w-6xl px-4 py-16 sm:px-6">
        <div class="text-center max-w-2xl mx-auto mb-12">
            <h2 class="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900 dark:text-white"><?= t('Four pillars, one platform') ?></h2>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-400"><?= t('Light on visitors, transparent for site owners, and secure by default.') ?></p>
        </div>
        <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
            <?php
            $pillarKeys = ['analytics', 'seo', 'security', 'uptime'];
            $pillarColors = [
                'analytics' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300',
                'seo' => 'bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300',
                'security' => 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300',
                'uptime' => 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
            ];
            foreach ($pillarKeys as $index => $key):
                $module = Brand::module($key);
            ?>
                <div class="from-card p-5 space-y-2.5">
                    <div class="h-10 w-10 rounded-lg flex items-center justify-center font-bold <?= $pillarColors[$key] ?>"><?= $index + 1 ?></div>
                    <h3 class="font-bold text-slate-900 dark:text-white"><?= Security::e($module['label']) ?></h3>
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-400"><?= Security::e($module['tagline']) ?></p>
                    <p class="text-xs leading-relaxed text-slate-600 dark:text-slate-400"><?= Security::e(t((string) $module['description'])) ?></p>
                </div>
            <?php endforeach; ?>
        </div>

        <?php $reporting = Brand::module('reports'); ?>
        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50/70 px-5 py-4 dark:border-emerald-900/60 dark:bg-emerald-950/30">
            <div>
                <h3 class="text-sm font-bold text-slate-900 dark:text-white"><?= Security::e($reporting['label']) ?></h3>
                <p class="text-[11px] font-semibold uppercase tracking-wide text-emerald-700 dark:text-emerald-400"><?= Security::e($reporting['tagline']) ?></p>
            </div>
            <p class="max-w-xl text-xs text-slate-600 dark:text-slate-400"><?= Security::e(t((string) $reporting['description'])) ?> <?= Security::e(t(Brand::MICROCOPY['export'])) ?></p>
        </div>
    </section>

    <!-- Privacy Invariants Strip -->
    <section id="privasi" class="border-y border-slate-200/80 bg-white py-14 dark:border-slate-800 dark:bg-[#0e1614]">
        <div class="mx-auto max-w-6xl px-4 sm:px-6">
            <div class="grid gap-8 lg:grid-cols-3">
                <div>
                    <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300"><?= t('Privacy & security invariants') ?></span>
                    <h2 class="mt-3 text-2xl font-bold text-slate-900 dark:text-white"><?= t('Built to respect privacy and scale') ?></h2>
                    <p class="mt-2 text-sm text-slate-600 dark:text-slate-400"><?= t('The architecture separates short-lived raw events from daily roll-ups, keeps no raw IP trail, and layers Origin validation with SSRF protection.') ?></p>
                </div>
                <div class="lg:col-span-2 grid gap-4 sm:grid-cols-2">
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                        <div class="font-semibold text-sm text-slate-900 dark:text-white"><?= t('No raw IP storage') ?></div>
                        <p class="mt-1 text-xs text-slate-600 dark:text-slate-400"><?= t('Daily visitor hash') ?> <code>SHA256(IP + UA + site_id + YYYY-MM-DD + salt)</code> <?= t('rotates automatically every day.') ?></p>
                    </div>
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                        <div class="font-semibold text-sm text-slate-900 dark:text-white"><?= t('Strict Origin & CORS validation') ?></div>
                        <p class="mt-1 text-xs text-slate-600 dark:text-slate-400"><?= t('The collector rejects requests from unregistered domains and only echoes an origin that matches the') ?> <code>site_key</code>.</p>
                    </div>
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                        <div class="font-semibold text-sm text-slate-900 dark:text-white"><?= t('SSRF guard on every probe') ?></div>
                        <p class="mt-1 text-xs text-slate-600 dark:text-slate-400"><?= t('Blocks private IPs, loopback, link-local and cloud metadata ranges, with a 10-second timeout and 1 MB cap.') ?></p>
                    </div>
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                        <div class="font-semibold text-sm text-slate-900 dark:text-white"><?= t('Quota guard & grace period') ?></div>
                        <p class="mt-1 text-xs text-slate-600 dark:text-slate-400"><?= t('At 100% quota a 3-day grace period starts with dashboard warnings before ingestion is paused.') ?></p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Pricing 3 Tiers -->
    <section id="harga" class="mx-auto max-w-6xl px-4 py-16 sm:px-6">
        <div class="text-center max-w-2xl mx-auto mb-12">
            <h2 class="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900 dark:text-white"><?= t('Transparent plans in Rupiah') ?></h2>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-400"><?= t('Start free forever and upgrade anytime with manual payment verification or idempotent gateway webhooks.') ?></p>
        </div>
        <div class="grid gap-6 lg:grid-cols-3">
            <!-- Free -->
            <div class="from-card p-6 flex flex-col justify-between">
                <div>
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-bold">Free</h3>
                        <p class="mt-1 text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-400"><?= Security::e((string) ($plans['free']['tagline'] ?? 'Start From the essentials.')) ?></p>
                        <span class="from-badge bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300"><?= t('Beginner') ?></span>
                    </div>
                    <div class="mt-4 flex items-baseline gap-1">
                        <span class="text-3xl font-extrabold">Rp0</span>
                        <span class="text-xs text-slate-500"><?= t('/mo') ?></span>
                    </div>
                    <ul class="mt-6 space-y-2.5 text-sm text-slate-600 dark:text-slate-300">
                        <li>&#10003; <strong>1</strong> <?= t('active domains') ?></li>
                        <li>&#10003; <strong>10.000</strong> <?= t('pageviews/month') ?></li>
                        <li>&#10003; Retensi data <strong>14 hari</strong></li>
                        <li>&#10003; Metrik inti &amp; real-time (5 menit)</li>
                        <li>&#10003; <?= t('Manual SEO & security audits (once a day)') ?></li>
                        <li class="text-slate-400 dark:text-slate-500">&mdash; <?= t('No CSV export / share link') ?></li>
                        <li class="text-slate-400 dark:text-slate-500">&mdash; <?= t('No automated uptime alerts') ?></li>
                    </ul>
                </div>
                <a href="/register" class="from-btn-secondary mt-6 w-full"><?= t('Start free') ?></a>
            </div>

            <!-- Starter -->
            <div class="from-card p-6 flex flex-col justify-between border-emerald-500 ring-2 ring-emerald-500/20 relative">
                <span class="absolute -top-3 right-5 rounded-full bg-emerald-600 px-3 py-0.5 text-[11px] font-semibold text-white"><?= t('Popular') ?></span>
                <div>
                    <h3 class="text-lg font-bold">Starter</h3>
                    <p class="mt-1 text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-400"><?= Security::e((string) ($plans['starter']['tagline'] ?? 'Grow From data to decisions.')) ?></p>
                    <div class="mt-4 flex items-baseline gap-1">
                        <span class="text-3xl font-extrabold">Rp25.000</span>
                        <span class="text-xs text-slate-500"><?= t('/mo') ?></span>
                    </div>
                    <ul class="mt-6 space-y-2.5 text-sm text-slate-600 dark:text-slate-300">
                        <li>&#10003; <strong>5</strong> <?= t('active domains') ?></li>
                        <li>&#10003; <strong>150.000</strong> <?= t('pageviews/month') ?></li>
                        <li>&#10003; Retensi data <strong>6 bulan</strong></li>
                        <li>&#10003; + Referrer, OS, Browser, UTM</li>
                        <li>&#10003; Export <strong>CSV</strong> &amp; 1 Share Link (watermark)</li>
                        <li>&#10003; Digest mingguan &amp; SEO lite mingguan</li>
                        <li>&#10003; Uptime check berkala + alert email</li>
                    </ul>
                </div>
                <a href="/register?plan=starter" class="from-btn-primary mt-6 w-full"><?= t('Choose Starter') ?></a>
            </div>

            <!-- Premium -->
            <div class="from-card p-6 flex flex-col justify-between">
                <div>
                    <div class="flex items-center justify-between">
                        <h3 class="text-lg font-bold">Premium</h3>
                        <p class="mt-1 text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-400"><?= Security::e((string) ($plans['premium']['tagline'] ?? 'Scale From monitoring to full visibility.')) ?></p>
                        <span class="from-badge bg-indigo-100 text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-300"><?= t('Complete') ?></span>
                    </div>
                    <div class="mt-4 flex items-baseline gap-1">
                        <span class="text-3xl font-extrabold">Rp100.000</span>
                        <span class="text-xs text-slate-500"><?= t('/mo') ?></span>
                    </div>
                    <ul class="mt-6 space-y-2.5 text-sm text-slate-600 dark:text-slate-300">
                        <li>&#10003; <strong>25</strong> <?= t('active domains') ?></li>
                        <li>&#10003; <strong>1.000.000</strong> <?= t('pageviews/month') ?></li>
                        <li>&#10003; Retensi data <strong>2 tahun</strong></li>
                        <li>&#10003; + Kota, Custom Events &amp; <strong>.xlsx</strong></li>
                        <li>&#10003; <strong>Read-Only API Key</strong> &amp; Multi-user/Tim</li>
                        <li>&#10003; Custom CNAME/Proxy &amp; Digest Harian/Mingguan</li>
                        <li>&#10003; <?= t('More frequent audits + SSL expiry & webhook alerts') ?></li>
                    </ul>
                </div>
                <a href="/register?plan=premium" class="from-btn-secondary mt-6 w-full"><?= t('Choose Premium') ?></a>
            </div>
        </div>
    </section>

    <footer class="border-t border-slate-200 py-8 text-center text-xs text-slate-500 dark:border-slate-800">
        <p class="font-semibold text-slate-600 dark:text-slate-300"><?= Security::e(Brand::NAME) ?></p>
        <p class="mt-1"><?= Security::e(Brand::tagline()) ?> &middot; <?= Security::e(Brand::PHILOSOPHY) ?></p>
        <p class="mt-1">&copy; <?= gmdate('Y') ?> From. <?= t('Built with native PHP, MariaDB/MySQL & Tailwind CSS.') ?></p>
    </footer>
    <script>
        (function () {
            var toggleTheme = function () {
                var isDark = document.documentElement.classList.toggle('dark');
                try { localStorage.setItem('from_theme', isDark ? 'dark' : 'light'); } catch (e) {}
            };
            ['landingThemeToggle', 'landingThemeToggleMobile'].forEach(function (id) {
                var btn = document.getElementById(id);
                if (btn) { btn.addEventListener('click', toggleTheme); }
            });

            var menu = document.getElementById('landingMenu');
            var backdrop = document.getElementById('landingMenuBackdrop');
            var openBtn = document.getElementById('landingMenuBtn');
            var closeBtn = document.getElementById('landingMenuCloseBtn');
            if (!menu || !openBtn) { return; }

            var setOpen = function (open) {
                menu.classList.toggle('translate-x-full', !open);
                menu.setAttribute('aria-hidden', open ? 'false' : 'true');
                openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (backdrop) { backdrop.classList.toggle('hidden', !open); }
                document.body.style.overflow = open ? 'hidden' : '';
            };
            openBtn.addEventListener('click', function () { setOpen(true); });
            if (closeBtn) { closeBtn.addEventListener('click', function () { setOpen(false); }); }
            if (backdrop) { backdrop.addEventListener('click', function () { setOpen(false); }); }
            Array.prototype.forEach.call(document.querySelectorAll('.landing-menu-link'), function (link) {
                link.addEventListener('click', function () { setOpen(false); });
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') { setOpen(false); }
            });
        })();
    </script>
</body>
</html>
