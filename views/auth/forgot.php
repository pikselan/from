<?php /** @var array $vars */ ?>
<h1 class="text-3xl font-extrabold tracking-tight">Lupa kata sandi</h1>
<p class="mt-2 text-sm text-slate-500 dark:text-slate-400">Masukkan email akun Anda; kami kirim tautan reset yang berlaku 1 jam.</p>

<form method="post" class="mt-8 space-y-5">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="forgot">
    <div>
        <label for="email" class="mb-1.5 block text-sm font-medium">Email</label>
        <input id="email" name="email" type="email" required autocomplete="email" placeholder="anda@domain.com"
               class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-700 dark:bg-slate-900">
    </div>
    <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white transition hover:bg-indigo-700">Kirim tautan reset</button>
</form>
<p class="mt-6 text-center text-sm"><a href="<?= e(from_url('login')) ?>" class="font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-400">← Kembali ke masuk</a></p>
