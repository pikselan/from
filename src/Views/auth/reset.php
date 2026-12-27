<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\SettingsService;

$appName = SettingsService::appName();
/** @var string $token @var ?string $error */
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
    <title><?= Security::e(Brand::title(t('Set new password'))) ?></title>
    <script>(function(){try{if(localStorage.getItem('from_theme')==='dark')document.documentElement.classList.add('dark');}catch(e){}})();</script>
    <link rel="stylesheet" href="<?= \From\Core\Asset::url('/assets/css/app.css') ?>">
</head>
<body class="min-h-full flex items-center justify-center bg-slate-50 p-4 font-sans dark:bg-[#0b1210]">
    <div class="w-full max-w-md">
        <div class="mb-6 text-center">
            <h1 class="text-2xl font-bold text-slate-900 dark:text-white"><?= t('Create new password') ?></h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400"><?= t('Use at least 8 strong characters') ?></p>
        </div>

        <div class="from-card p-6 sm:p-7 space-y-4">
            <?php if (!empty($error)): ?>
                <div class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-sm text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/50 dark:text-rose-300">
                    <?= Security::e($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="/reset-password" class="space-y-4">
                <?= Security::csrfField() ?>
                <input type="hidden" name="token" value="<?= Security::e($token) ?>">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('New password') ?></label>
                    <input type="password" name="password" required minlength="8" placeholder="Minimal 8 karakter" class="from-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('Confirm new password') ?></label>
                    <input type="password" name="password_confirm" required minlength="8" placeholder="<?= Security::e(t('Repeat new password')) ?>" class="from-input">
                </div>
                <button type="submit" class="from-btn-primary w-full py-2.5"><?= t('Save new password') ?></button>
            </form>
        </div>
    </div>
</body>
</html>
