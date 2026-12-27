<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\SettingsService;

$appName = SettingsService::appName();
/** @var ?string $error @var ?string $notice @var ?string $devResetUrl @var string $email */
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
    <title><?= Security::e(Brand::title(t('Forgot password'))) ?></title>
    <script>(function(){try{if(localStorage.getItem('from_theme')==='dark')document.documentElement.classList.add('dark');}catch(e){}})();</script>
    <link rel="stylesheet" href="<?= \From\Core\Asset::url('/assets/css/app.css') ?>">
</head>
<body class="min-h-full flex items-center justify-center bg-slate-50 p-4 font-sans dark:bg-[#0b1210]">
    <div class="w-full max-w-md">
        <div class="mb-6 text-center">
            <a href="/" class="inline-flex items-center gap-2.5">
                <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-600 text-white font-bold dark:bg-emerald-500 dark:text-slate-950">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 19V5h14M4 12h10" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
                <span class="text-xl font-bold text-slate-900 dark:text-white"><?= Security::e($appName) ?></span>
            </a>
            <h1 class="mt-4 text-2xl font-bold text-slate-900 dark:text-white"><?= t('Reset password') ?></h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400"><?= t('Enter your account email to receive a single-use reset link') ?></p>
        </div>

        <div class="from-card p-6 sm:p-7 space-y-4">
            <?php if (!empty($error)): ?>
                <div class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-sm text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/50 dark:text-rose-300">
                    <?= Security::e($error) ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($notice)): ?>
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3.5 py-2.5 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300 space-y-2">
                    <div><?= Security::e($notice) ?></div>
                    <?php if (!empty($devResetUrl)): ?>
                        <div class="pt-2 border-t border-emerald-200 dark:border-emerald-800 text-xs">
                            <span class="font-semibold"><?= t('Local / log-mail mode — reset link:') ?></span><br>
                            <a href="<?= Security::e($devResetUrl) ?>" class="underline break-all font-mono"><?= Security::e($devResetUrl) ?></a>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="/forgot-password" class="space-y-4">
                <?= Security::csrfField() ?>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('Registered email') ?></label>
                    <input type="email" name="email" required value="<?= Security::e($email ?? '') ?>" placeholder="nama@domain.com" class="from-input">
                </div>
                <button type="submit" class="from-btn-primary w-full py-2.5"><?= t('Send reset link') ?></button>
            </form>
        </div>

        <div class="mt-5 flex flex-col items-center gap-3">
    <?php $variant = 'bare'; require __DIR__ . '/../partials/lang-switcher.php'; ?>
    <p class="text-center text-sm text-slate-600 dark:text-slate-400">
            <a href="/login" class="font-semibold text-emerald-600 hover:underline dark:text-emerald-400">&larr; <?= t('Back to sign in') ?></a>
        </p>
    </div>
</body>
</html>
