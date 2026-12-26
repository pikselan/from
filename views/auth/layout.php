<?php
/** @var string $title */
/** @var string $contentView */
declare(strict_types=1);
?><!doctype html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="From — privacy-first web analytics, SEO diagnostic, security header & uptime monitoring.">
    <title><?= e($title ?? 'From') ?> — From</title>
    <link rel="stylesheet" href="<?= e(from_url('assets/app.css')) ?>">
    <script src="<?= e(from_url('assets/app.js')) ?>"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased dark:bg-slate-950 dark:text-slate-100">
    <div class="flex min-h-screen flex-col lg:flex-row">
        <!-- Brand panel -->
        <aside class="relative hidden w-1/2 flex-col justify-between overflow-hidden bg-slate-900 p-12 text-white lg:flex dark:bg-slate-900">
            <div class="pointer-events-none absolute -right-24 -top-24 h-96 w-96 rounded-full bg-indigo-600/30 blur-3xl"></div>
            <div class="pointer-events-none absolute -bottom-32 -left-16 h-80 w-80 rounded-full bg-violet-600/20 blur-3xl"></div>
            <div class="relative z-10 flex items-center gap-3">
                <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-indigo-500 text-lg font-black shadow-lg shadow-indigo-500/30">F</div>
                <span class="text-2xl font-extrabold tracking-tight">From</span>
                <span class="ml-2 rounded-full border border-indigo-400/30 bg-indigo-500/10 px-2.5 py-0.5 text-xs font-medium text-indigo-200">Privacy-first</span>
            </div>
            <div class="relative z-10 max-w-lg">
                <h2 class="text-4xl font-extrabold leading-tight tracking-tight">Satu snippet. Seluruh kesehatan situs Anda.</h2>
                <p class="mt-5 text-base leading-relaxed text-slate-300">Analitik pengunjung tanpa IP mentah, SEO diagnostic lite, kebersihan header keamanan & TLS, serta monitor uptime & latensi — ringan untuk cPanel shared hosting.</p>
                <div class="mt-9 grid grid-cols-2 gap-4 text-sm">
                    <div class="rounded-xl border border-white/10 bg-white/5 p-4"><div class="font-semibold text-indigo-300">&lt; 2 KB</div><div class="mt-1 text-slate-400">Snippet tracker tanpa cookie</div></div>
                    <div class="rounded-xl border border-white/10 bg-white/5 p-4"><div class="font-semibold text-indigo-300">Hash harian</div><div class="mt-1 text-slate-400">IP tidak pernah disimpan mentah</div></div>
                    <div class="rounded-xl border border-white/10 bg-white/5 p-4"><div class="font-semibold text-indigo-300">A–F Security</div><div class="mt-1 text-slate-400">HSTS, CSP, TLS & rekomendasi</div></div>
                    <div class="rounded-xl border border-white/10 bg-white/5 p-4"><div class="font-semibold text-indigo-300">Cron tunggal</div><div class="mt-1 text-slate-400">Tanpa daemon, aman di LVE</div></div>
                </div>
            </div>
            <p class="relative z-10 text-xs text-slate-500">© <?= date('Y') ?> From · Dibuat untuk web yang lebih bersih.</p>
        </aside>

        <!-- Form panel -->
        <main class="flex flex-1 flex-col justify-center px-6 py-12 sm:px-12 lg:px-16">
            <div class="mb-8 flex items-center justify-between lg:justify-end">
                <div class="flex items-center gap-2 lg:hidden">
                    <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-indigo-600 text-base font-black text-white">F</div>
                    <span class="text-xl font-extrabold">From</span>
                </div>
                <button type="button" data-theme-toggle class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-medium text-slate-600 transition hover:bg-slate-100 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800">◐ Tema</button>
            </div>
            <div class="mx-auto w-full max-w-md">
                <?php if (!empty($error)): ?>
                    <div class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-300" role="alert"><?= e($error) ?></div>
                <?php endif; ?>
                <?php if (!empty($success)): ?>
                    <div class="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300" role="status"><?= e($success) ?></div>
                <?php endif; ?>
                <?php from_view($contentView, get_defined_vars()); ?>
            </div>
        </main>
    </div>
</body>
</html>
