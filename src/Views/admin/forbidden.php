<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array<string, mixed> $user */
?>
<div class="from-card mx-auto max-w-lg p-6 text-center">
    <div class="mx-auto mb-3 flex h-11 w-11 items-center justify-center rounded-full bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300">
        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </div>
    <h1 class="text-base font-bold text-slate-900 dark:text-white">403 — Akses ditolak</h1>
    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
        Akun <strong><?= Security::e((string) $user['email']) ?></strong> tidak memiliki hak superadmin.
    </p>
    <div class="mt-4 flex justify-center gap-2">
        <a href="/app" class="from-btn-primary">Kembali ke dashboard</a>
        <a href="/admin" class="from-btn-secondary">Coba lagi</a>
    </div>
</div>
