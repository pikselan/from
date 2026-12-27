<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\SettingsService;

/**
 * Halaman penolakan akses mandiri (tanpa layout admin) — dipakai untuk tamu
 * yang bukan superadmin dan untuk IP di luar allowlist. Sengaja tidak memuat
 * navigasi panel admin agar tidak membocorkan struktur back-office.
 *
 * @var string $pageTitle
 * @var string $message
 * @var array<string, mixed> $user
 */
$appName = SettingsService::appName();
?>
<!DOCTYPE html>
<html lang="<?= I18n::htmlLang() ?>" class="h-full">
<head>
    <meta charset="UTF-8">
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= Security::e(Brand::title($pageTitle)) ?></title>
    <script>
        (function () {
            try {
                if (localStorage.getItem('from_theme') === 'dark') document.documentElement.classList.add('dark');
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="<?= \From\Core\Asset::url('/assets/css/app.css') ?>">
</head>
<body class="flex min-h-full items-center justify-center bg-slate-50 px-4 py-10 font-sans antialiased dark:bg-[#0a100f]">
    <main class="from-card w-full max-w-md p-6 text-center">
        <span class="mx-auto mb-3 flex h-11 w-11 items-center justify-center rounded-full bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300">
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </span>
        <h1 class="text-base font-bold text-slate-900 dark:text-white">403 — <?= Security::e(t('Access denied')) ?></h1>
        <p class="mt-2 text-xs leading-relaxed text-slate-500 dark:text-slate-400"><?= Security::e($message) ?></p>
        <p class="mt-3 text-[11px] text-slate-400 dark:text-slate-500"><?= Security::e($appName) ?> · <?= Security::e($pageTitle) ?></p>
        <div class="mt-5 flex flex-wrap justify-center gap-2">
            <a href="/app" class="from-btn-primary"><?= t('Back to dashboard') ?></a>
            <a href="/" class="from-btn-secondary"><?= t('Back to From home') ?></a>
        </div>
        <div class="mt-4 flex justify-center">
            <?php $variant = 'bare'; require __DIR__ . '/../partials/lang-switcher.php'; ?>
        </div>
    </main>
</body>
</html>
