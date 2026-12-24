<?php /** @var array $vars */ ?>
<h1 class="text-3xl font-extrabold tracking-tight">Selamat datang kembali</h1>
<p class="mt-2 text-sm text-slate-500 dark:text-slate-400">Masuk untuk melihat analitik dan kesehatan domain Anda.</p>

<form method="post" class="mt-8 space-y-5">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="login">
    <div>
        <label for="email" class="mb-1.5 block text-sm font-medium">Email</label>
        <input id="email" name="email" type="email" required autocomplete="email" placeholder="anda@domain.com"
               class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-700 dark:bg-slate-900">
    </div>
    <div>
        <div class="mb-1.5 flex items-center justify-between">
            <label for="password" class="text-sm font-medium">Kata sandi</label>
            <a href="<?= e(from_url('forgot')) ?>" class="text-xs font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-400">Lupa kata sandi?</a>
        </div>
        <input id="password" name="password" type="password" required autocomplete="current-password" placeholder="••••••••"
               class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-700 dark:bg-slate-900">
    </div>
    <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-slate-950">Masuk ke From</button>
</form>
<p class="mt-6 text-center text-sm text-slate-500 dark:text-slate-400">Belum punya akun? <a href="<?= e(from_url('register')) ?>" class="font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-400">Daftar gratis</a></p>
