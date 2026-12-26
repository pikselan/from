<?php

declare(strict_types=1);

use From\Core\Security;

/** @var string $message */
?>
<div class="from-card mx-auto max-w-lg p-6">
    <h1 class="text-base font-bold text-slate-900 dark:text-white">Permintaan tidak dapat diproses</h1>
    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400"><?= Security::e($message) ?></p>
    <div class="mt-4 flex gap-2">
        <a href="/admin" class="from-btn-primary">Ringkasan</a>
        <a href="/admin/users" class="from-btn-secondary">Daftar tenant</a>
    </div>
</div>
