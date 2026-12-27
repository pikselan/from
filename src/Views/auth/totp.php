<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\Security;
use From\Services\SettingsService;

$appName = SettingsService::appName();
/** @var ?string $error */
$csrfToken = Security::csrfToken();
?>
<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="UTF-8">
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e(Brand::title('Verifikasi 2FA')) ?></title>
    <script>(function(){try{if(localStorage.getItem('from_theme')==='dark')document.documentElement.classList.add('dark');}catch(e){}})();</script>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body class="min-h-full flex items-center justify-center p-4 font-sans">
    <div class="w-full max-w-sm">
        <div class="mb-6 text-center">
            <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-xl bg-emerald-600 text-white dark:bg-emerald-500">
                <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 11v6m0-10h.01M4.5 20h15a1.5 1.5 0 001.3-2.25l-7.5-13a1.5 1.5 0 00-2.6 0l-7.5 13A1.5 1.5 0 004.5 20z"/></svg>
            </span>
            <h1 class="mt-4 text-xl font-bold text-slate-900 dark:text-white">Verifikasi dua langkah</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Masukkan 6 digit dari aplikasi authenticator Anda.</p>
        </div>
        <form method="post" action="/login/totp" class="from-card space-y-4 p-6">
            <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
            <?php if (!empty($error)): ?>
                <div class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-sm text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/50 dark:text-rose-300">
                    <?= Security::e($error) ?>
                </div>
            <?php endif; ?>
            <div>
                <label for="code" class="mb-1.5 block text-xs font-semibold text-slate-700 dark:text-slate-300">Kode 2FA</label>
                <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required
                       class="from-input text-center font-mono text-2xl tracking-[0.4em]" placeholder="000000">
            </div>
            <button type="submit" class="from-btn-primary w-full">Verifikasi & Masuk</button>
            <p class="text-center text-[11px] text-slate-400">Sesi verifikasi berlaku 5 menit. <a href="/login" class="text-emerald-600 hover:underline dark:text-emerald-400">Kembali ke login</a></p>
        </form>
    </div>
</body>
</html>
