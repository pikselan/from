<?php /** @var array $vars */ ?>
<h1 class="text-3xl font-extrabold tracking-tight">Mulai gratis</h1>
<p class="mt-2 text-sm text-slate-500 dark:text-slate-400">1 domain, 10.000 pageview/bulan, tanpa kartu kredit.</p>

<form method="post" class="mt-8 space-y-5">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="register">
    <div>
        <label for="name" class="mb-1.5 block text-sm font-medium">Nama lengkap</label>
        <input id="name" name="name" type="text" required minlength="2" maxlength="120" autocomplete="name" placeholder="Nama Anda"
               class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-700 dark:bg-slate-900">
    </div>
    <div>
        <label for="email" class="mb-1.5 block text-sm font-medium">Email</label>
        <input id="email" name="email" type="email" required autocomplete="email" placeholder="anda@domain.com"
               class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-700 dark:bg-slate-900">
    </div>
    <div>
        <label for="password" class="mb-1.5 block text-sm font-medium">Kata sandi</label>
        <input id="password" name="password" type="password" required minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter"
               class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-700 dark:bg-slate-900">
        <p class="mt-1.5 text-xs text-slate-400">Minimal 8 karakter, disimpan dengan bcrypt.</p>
    </div>
    <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700">Buat akun From</button>
</form>
<p class="mt-6 text-center text-sm text-slate-500 dark:text-slate-400">Sudah punya akun? <a href="<?= e(from_url('login')) ?>" class="font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-400">Masuk</a></p>
