<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\SettingsService;

/** @var array<string, mixed> $user */
/** @var string $activeNav */
/** @var string $pageTitle */
/** @var string $pageContent */
/** @var string $csrfToken */

$appName = SettingsService::appName();
$adminNav = [
    'overview' => ['label' => t('Overview'), 'href' => '/admin'],
    'users' => ['label' => t('Users'), 'href' => '/admin/users'],
    'sites' => ['label' => t('Domains'), 'href' => '/admin/sites'],
    'payments' => ['label' => t('Payments'), 'href' => '/admin/payments'],
    'audit' => ['label' => t('Audit log'), 'href' => '/admin/audit'],
    'settings' => ['label' => t('Configuration'), 'href' => '/admin/settings'],
    'ops' => ['label' => t('Operations'), 'href' => '/admin/ops'],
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
    <meta name="robots" content="noindex, nofollow">
    <title><?= Security::e(Brand::title($pageTitle . ' · Admin')) ?></title>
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
    <link rel="stylesheet" href="<?= \From\Core\Asset::url('/assets/css/app.css') ?>">
</head>
<body class="h-full font-sans antialiased bg-slate-50 dark:bg-[#0b1210]">
<header class="border-b border-slate-200 bg-white dark:border-slate-800 dark:bg-[#0e1614]">
    <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-6">
        <a href="/admin" class="flex items-center gap-2.5">
            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-slate-900 text-white dark:bg-emerald-500 dark:text-slate-950">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </span>
            <span class="leading-tight">
                <span class="block text-sm font-bold tracking-tight text-slate-900 dark:text-white"><?= Security::e($appName) ?> Admin</span>
                <span class="block text-[10px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Superadmin · Web Analytics & Monitoring</span>
            </span>
        </a>
        <div class="flex items-center gap-2 text-xs">
            <?php $variant = 'bare'; require __DIR__ . '/../partials/lang-switcher.php'; ?>
            <span class="hidden text-slate-500 dark:text-slate-400 sm:inline"><?= Security::e((string) $user['email']) ?></span>
            <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300">Superadmin</span>
            <a href="/app" class="from-btn-secondary"><?= t('Tenant dashboard') ?></a>
            <form method="post" action="/logout" class="inline">
                <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                <button type="submit" class="from-btn-secondary"><?= t('Sign out') ?></button>
            </form>
        </div>
    </div>
    <nav class="mx-auto flex max-w-7xl gap-1 overflow-x-auto px-4 pb-2 sm:px-6">
        <?php foreach ($adminNav as $key => $item): ?>
            <a href="<?= Security::e($item['href']) ?>"
               class="rounded-lg px-3 py-1.5 text-sm font-medium transition <?= $activeNav === $key
                   ? 'bg-slate-900 text-white dark:bg-emerald-500 dark:text-slate-950'
                   : 'text-slate-600 hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-slate-800/70' ?>">
                <?= Security::e($item['label']) ?>
            </a>
        <?php endforeach; ?>
    </nav>
</header>

<main class="mx-auto max-w-7xl px-4 py-6 sm:px-6">
    <?= $pageContent ?>
</main>

<footer class="mx-auto max-w-7xl px-4 pb-8 text-[11px] text-slate-400 dark:text-slate-600 sm:px-6">
    <?= Security::e(Brand::NAME) ?> · <?= t('Admin console · server time in UTC · every action is written to the audit log') ?>
</footer>
</body>
</html>
