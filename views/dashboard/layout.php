<?php
/** @var array $user @var string $title @var string $active @var string $bodyView @var array $vars @var array $flash */
declare(strict_types=1);
use From\Sites;
$plan = $user['plan'];
$limit = (int) $plan['monthly_pv'];
$used  = (int) ($user['pv_used'] ?? 0);
$pct   = $limit > 0 ? min(100, (int) round($used / $limit * 100)) : 0;
$graceUntil = $user['usage_grace_until'] ?? $user['sub_grace_until'] ?? null;
$graceActive = $graceUntil && strtotime($graceUntil . ' UTC') > time();
$paused = !empty($user['paused_at']);
$nav = [
    'dashboard' => ['Ringkasan', 'M4 3h16a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1zm1 8h6V4H5zm8-7v7h6V4zm-8 9v6h6v-6zm8 0v6h6v-6z'],
    'analytics' => ['Analitik', 'M3 3v18h18M7 15l4-5 3 3 5-7'],
    'domains'   => ['Domain', 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 0c3 3 4 6.5 4 10s-1 7-4 10m0-20c-3 3-4 6.5-4 10s1 7 4 10M2 12h20'],
    'audits'    => ['Diagnostik', 'M9 12l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0z'],
    'uptime'    => ['Uptime', 'M13 2L3 14h8l-1 8 10-12h-8l1-8z'],
    'billing'   => ['Langganan', 'M3 7h18v12H3zM3 10h18M7 15h4'],
    'settings'  => ['Pengaturan', 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm8-3a8 8 0 0 0-.2-1.8l2-1.5-2-3.4-2.4 1a8 8 0 0 0-3-1.7L14 3h-4l-.4 2.6a8 8 0 0 0-3 1.7l-2.4-1-2 3.4 2 1.5A8 8 0 0 0 4 12c0 .6.1 1.2.2 1.8l-2 1.5 2 3.4 2.4-1a8 8 0 0 0 3 1.7L10 21h4l.4-2.6a8 8 0 0 0 3-1.7l2.4 1 2-3.4-2-1.5c.1-.6.2-1.2.2-1.8z'],
];
?><!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(\From\Security::csrfToken()) ?>">
    <title><?= e($title) ?> · From</title>
    <link rel="stylesheet" href="<?= e(from_url('assets/app.css')) ?>">
    <script src="<?= e(from_url('assets/app.js')) ?>"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased dark:bg-slate-950 dark:text-slate-100">
<div class="flex min-h-screen">
    <!-- Mobile backdrop -->
    <div id="nav-backdrop" class="fixed inset-0 z-30 hidden bg-slate-900/50 lg:hidden" data-nav-close></div>

    <!-- Sidebar -->
    <aside id="app-sidebar" class="fixed inset-y-0 left-0 z-40 flex w-64 -translate-x-full flex-col border-r border-slate-200 bg-white transition-transform duration-200 lg:static lg:translate-x-0 dark:border-slate-800 dark:bg-slate-900">
        <div class="flex h-16 items-center gap-2.5 border-b border-slate-100 px-5 dark:border-slate-800">
            <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-indigo-600 text-base font-black text-white shadow-sm shadow-indigo-500/30">F</div>
            <div>
                <div class="text-lg font-extrabold leading-none tracking-tight">From</div>
                <div class="mt-1 text-[10px] font-medium uppercase tracking-wider text-slate-400">Privacy analytics</div>
            </div>
            <button type="button" class="ml-auto rounded-lg p-1.5 text-slate-400 lg:hidden" data-nav-close aria-label="Tutup menu">✕</button>
        </div>

        <nav class="flex-1 space-y-1 px-3 py-4">
            <div class="px-3 pb-2 text-[10px] font-bold uppercase tracking-widest text-slate-400">Workspace</div>
            <?php foreach ($nav as $key => $item): ?>
                <a href="<?= e(from_url($key)) ?>"
                   class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition <?= $active === $key ? 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-white' ?>">
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="<?= e($item[1]) ?>"/></svg>
                    <span><?= e($item[0]) ?></span>
                    <?php if ($key === 'domains'): ?><span class="ml-auto rounded-md bg-slate-100 px-1.5 py-0.5 text-[11px] text-slate-500 dark:bg-slate-800"><?= (int) Sites::activeCount((int) $user['id']) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <!-- Kuota & paket -->
        <div class="border-t border-slate-100 p-4 dark:border-slate-800">
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-3.5 dark:border-slate-800 dark:bg-slate-950/60">
                <div class="flex items-center justify-between text-xs">
                    <span class="font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400"><?= e($plan['name']) ?></span>
                    <span class="font-semibold text-slate-700 dark:text-slate-200"><?= number_format($used) ?> / <?= number_format($limit) ?></span>
                </div>
                <div class="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-slate-200 dark:bg-slate-800">
                    <div class="h-full rounded-full <?= $pct >= 100 ? 'bg-rose-500' : ($pct >= 80 ? 'bg-amber-500' : 'bg-indigo-600') ?> <?= $pct <= 0 ? 'w-0' : ($pct >= 100 ? 'w-full' : ($pct >= 80 ? 'w-4/5' : ($pct >= 50 ? 'w-1/2' : ($pct >= 25 ? 'w-1/4' : 'w-1/12')))) ?>"></div>
                </div>
                <div class="mt-2 flex items-center justify-between text-[11px] text-slate-400">
                    <span>Pageview bulan ini</span>
                    <a href="<?= e(from_url('billing')) ?>" class="font-semibold text-indigo-600 dark:text-indigo-400">Upgrade →</a>
                </div>
            </div>
            <form method="post" class="mt-3">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="logout">
                <div class="flex items-center gap-2.5 px-1">
                    <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-xs font-bold text-indigo-700 dark:bg-indigo-500/20 dark:text-indigo-300"><?= e(mb_strtoupper(mb_substr((string) $user['name'], 0, 1))) ?></div>
                    <div class="min-w-0 flex-1">
                        <div class="truncate text-xs font-semibold"><?= e($user['name']) ?></div>
                        <div class="truncate text-[11px] text-slate-400"><?= e($user['email']) ?></div>
                    </div>
                    <button type="submit" title="Keluar" class="rounded-lg px-2 py-1 text-xs text-slate-400 hover:bg-slate-100 hover:text-rose-600 dark:hover:bg-slate-800">↪</button>
                </div>
            </form>
        </div>
    </aside>

    <!-- Main -->
    <div class="flex min-w-0 flex-1 flex-col">
        <header class="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-slate-200 bg-white/80 px-4 backdrop-blur sm:px-6 lg:px-8 dark:border-slate-800 dark:bg-slate-900/80">
            <button type="button" class="rounded-lg border border-slate-200 p-2 text-slate-500 lg:hidden dark:border-slate-700" data-nav-open aria-label="Buka menu">☰</button>
            <h1 class="truncate text-lg font-bold tracking-tight"><?= e($title) ?></h1>
            <div class="ml-auto flex items-center gap-2">
                <span class="hidden rounded-full border border-slate-200 px-2.5 py-1 text-[11px] font-semibold text-slate-500 sm:inline-flex dark:border-slate-700 dark:text-slate-400">Status: <?= e(ucfirst(str_replace('_', ' ', (string) ($user['sub_status'] ?? 'trial')))) ?></span>
                <button type="button" data-theme-toggle class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 transition hover:bg-slate-100 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300 dark:hover:bg-slate-700">◐ Tema</button>
            </div>
        </header>

        <main class="mx-auto w-full max-w-7xl flex-1 px-4 py-6 sm:px-6 lg:px-8">
            <?php if ($paused): ?>
                <div class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-200">
                    <strong>Pencatatan dijeda.</strong> Kuota <?= e($plan['name']) ?> (<?= number_format($limit) ?> pageview/bulan) telah habis dan grace period 3 hari berakhir. Upgrade paket atau tunggu siklus berikutnya untuk melanjutkan pencatatan.
                </div>
            <?php elseif ($graceActive || $pct >= 100): ?>
                <div class="mb-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200">
                    <strong>Grace period aktif ⏳</strong> Kuota pageview bulanan telah mencapai 100%. Pencatatan tetap berjalan hingga <strong><?= e($graceUntil ? date('d M Y H:i', strtotime($graceUntil . ' UTC')) : '-') ?> UTC</strong> (3 hari), lalu akan dijeda. Hindari boncos dengan upgrade paket.
                </div>
            <?php endif; ?>

            <?php if (!empty($flash['success'])): ?>
                <div class="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-200" role="status"><?= e($flash['success']) ?></div>
            <?php endif; ?>
            <?php $err = from_flash('error'); if ($err): ?>
                <div class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-200" role="alert"><?= e($err) ?></div>
            <?php endif; ?>

            <?php from_view($bodyView, $vars); ?>
        </main>

        <footer class="border-t border-slate-200 px-6 py-4 text-center text-[11px] text-slate-400 dark:border-slate-800">From · Privacy-first analytics · Retensi <?= (int) $plan['retention_days'] ?> hari</footer>
    </div>
</div>
</body>
</html>
