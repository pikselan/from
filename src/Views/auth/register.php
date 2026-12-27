<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\SettingsService;

$appName = SettingsService::appName();
/** @var ?string $error @var string $name @var string $email @var string $plan */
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
    <title><?= Security::e(Brand::title(t('Sign up'))) ?></title>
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
            <h1 class="mt-4 text-2xl font-bold text-slate-900 dark:text-white"><?= t('Create your From account') ?></h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400"><?= t('Active in 10 seconds, no credit card required') ?></p>
        </div>

        <div class="from-card p-6 sm:p-7 space-y-4">
            <?php if (!empty($error)): ?>
                <div class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-sm text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/50 dark:text-rose-300">
                    <?= Security::e($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="/register" class="space-y-4">
                <?= Security::csrfField() ?>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('Full name') ?></label>
                    <input type="text" name="name" required value="<?= Security::e($name ?? '') ?>" placeholder="<?= Security::e(t('Jane Doe')) ?>" class="from-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Email</label>
                    <input type="email" name="email" required value="<?= Security::e($email ?? '') ?>" placeholder="raka@domain.id" class="from-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Password</label>
                    <input type="password" name="password" required minlength="8" placeholder="<?= Security::e(t('At least 8 characters')) ?>" class="from-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('Starting plan') ?></label>
                    <?php
                    /** @var bool $trialEnabled */
                    /** @var int $trialDays */
                    $trialEnabled = (bool) ($trialEnabled ?? true);
                    $trialDays = (int) ($trialDays ?? 14);
                    $selectedPlan = $trialEnabled ? (string) ($plan ?? 'free') : 'free';
                    ?>
                    <select name="plan" class="from-input">
                        <option value="free" <?= $selectedPlan === 'free' ? 'selected' : '' ?>><?= t('Free — Rp0/mo (1 domain, 10,000 pv)') ?></option>
                        <?php if ($trialEnabled): ?>
                            <option value="starter" <?= $selectedPlan === 'starter' ? 'selected' : '' ?>><?= t('Starter — :days-day free trial, then Rp25,000/mo (5 domains, 150,000 pv)', ['days' => $trialDays]) ?></option>
                            <option value="premium" <?= $selectedPlan === 'premium' ? 'selected' : '' ?>><?= t('Premium — :days-day free trial, then Rp100,000/mo (25 domains, 1,000,000 pv)', ['days' => $trialDays]) ?></option>
                        <?php endif; ?>
                    </select>
                    <p class="mt-1 text-[11px] text-slate-400">
                        <?= $trialEnabled
                            ? t('The free trial can be used once per account; after it ends, paid plans need a verified payment.')
                            : t('The free trial is disabled by the operator — paid plans activate after the payment is verified.') ?>
                    </p>
                </div>
                <button type="submit" class="from-btn-primary w-full py-2.5"><?= t('Sign up & create workspace') ?></button>
            </form>
        </div>

        <p class="mt-5 text-center text-sm text-slate-600 dark:text-slate-400">
            <?= t('Already have an account?') ?> <a href="/login" class="font-semibold text-emerald-600 hover:underline dark:text-emerald-400"><?= t('Sign in') ?></a>
        </p>
    </div>
    <div class="mt-4 flex flex-col items-center gap-2">
    <?php $variant = 'bare'; require __DIR__ . '/../partials/lang-switcher.php'; ?>
    <p class="text-center text-[11px] text-slate-400"><?= Security::e(Brand::NAME) ?> · <?= Security::e(Brand::tagline()) ?></p>
</div>
</body>
</html>
