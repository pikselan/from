<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\Security;
use From\Services\SettingsService;

$appName = SettingsService::appName();
/** @var ?string $error @var string $name @var string $email @var string $plan */
?>
<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="UTF-8">
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="icon" type="image/png" sizes="192x192" href="/favicon-192.png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e(Brand::title('Daftar')) ?></title>
    <script>(function(){try{if(localStorage.getItem('from_theme')==='dark')document.documentElement.classList.add('dark');}catch(e){}})();</script>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body class="min-h-full flex items-center justify-center p-4 font-sans">
    <div class="w-full max-w-md">
        <div class="mb-6 text-center">
            <a href="/" class="inline-flex items-center gap-2.5">
                <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-600 text-white font-bold dark:bg-emerald-500 dark:text-slate-950">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 19V5h14M4 12h10" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
                <span class="text-xl font-bold text-slate-900 dark:text-white"><?= Security::e($appName) ?></span>
            </a>
            <h1 class="mt-4 text-2xl font-bold text-slate-900 dark:text-white">Buat Akun From</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Langsung aktif dalam 10 detik, tanpa kartu kredit</p>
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
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Nama Lengkap</label>
                    <input type="text" name="name" required value="<?= Security::e($name ?? '') ?>" placeholder="Raka Pratama" class="from-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Email</label>
                    <input type="email" name="email" required value="<?= Security::e($email ?? '') ?>" placeholder="raka@domain.id" class="from-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Password</label>
                    <input type="password" name="password" required minlength="8" placeholder="Minimal 8 karakter" class="from-input">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Paket Awal</label>
                    <select name="plan" class="from-input">
                        <option value="free" <?= ($plan ?? 'free') === 'free' ? 'selected' : '' ?>>Free — Rp0/bln (1 domain, 10.000 pv)</option>
                        <option value="starter" <?= ($plan ?? '') === 'starter' ? 'selected' : '' ?>>Starter Trial 14 Hari — Rp25.000/bln (5 domain, 150.000 pv)</option>
                        <option value="premium" <?= ($plan ?? '') === 'premium' ? 'selected' : '' ?>>Premium Trial 14 Hari — Rp100.000/bln (25 domain, 1.000.000 pv)</option>
                    </select>
                </div>
                <button type="submit" class="from-btn-primary w-full py-2.5">Daftar & Buat Workspace</button>
            </form>
        </div>

        <p class="mt-5 text-center text-sm text-slate-600 dark:text-slate-400">
            Sudah punya akun? <a href="/login" class="font-semibold text-emerald-600 hover:underline dark:text-emerald-400">Masuk di sini</a>
        </p>
    </div>
    <p class="mt-4 text-center text-[11px] text-slate-400"><?= Security::e(Brand::NAME) ?> · <?= Security::e(Brand::tagline()) ?></p>
</body>
</html>
