<?php /** @var string $token */ ?>
<h1 class="text-3xl font-extrabold tracking-tight">Atur ulang kata sandi</h1>
<p class="mt-2 text-sm text-slate-500 dark:text-slate-400">Tentukan kata sandi baru untuk akun From Anda.</p>

<form method="post" class="mt-8 space-y-5">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="reset">
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <div>
        <label for="password" class="mb-1.5 block text-sm font-medium">Kata sandi baru</label>
        <input id="password" name="password" type="password" required minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter"
               class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-700 dark:bg-slate-900">
    </div>
    <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white transition hover:bg-indigo-700">Simpan kata sandi baru</button>
</form>
