<?php
use From\Plans;
use From\Sites;
/** @var array $user */
$plan = $user['plan'];
$sites = Sites::allForUser((int) $user['id']);
$activeCount = Sites::activeCount((int) $user['id']);
$maxSites = (int) $plan['max_sites'];
$shares = Sites::shareLinks((int) $user['id']);
$overQuota = $activeCount > $maxSites;
$timezones = ['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura', 'UTC', 'Asia/Singapore', 'Asia/Bangkok', 'Europe/London', 'America/New_York'];
?>
<div class="space-y-6">
    <?php if ($overQuota): ?>
        <section class="rounded-2xl border border-amber-300 bg-amber-50 p-5 dark:border-amber-800/60 dark:bg-amber-950/30">
            <div class="flex items-start gap-3">
                <div class="text-2xl">⚠️</div>
                <div class="flex-1">
                    <h2 class="text-base font-bold text-amber-900 dark:text-amber-200">Pilih domain yang tetap aktif (Downgrade Rule)</h2>
                    <p class="mt-1 text-sm text-amber-800 dark:text-amber-300">Paket <strong><?= e($plan['name']) ?></strong> mengizinkan maksimal <?= $maxSites ?> domain aktif, tetapi Anda memiliki <?= $activeCount ?>. Centang maksimal <?= $maxSites ?> domain di bawah; sisanya akan diarsipkan secara deterministik.</p>
                    <form method="post" class="mt-4 space-y-2">
                        <?= csrf_field() ?><input type="hidden" name="action" value="site_select_active"><input type="hidden" name="_back" value="domains">
                        <?php foreach ($sites as $s): ?>
                            <label class="flex items-center gap-3 rounded-xl border border-amber-200 bg-white/70 px-3 py-2 text-sm dark:border-amber-900/50 dark:bg-slate-900/60">
                                <input type="checkbox" name="keep[]" value="<?= (int) $s['id'] ?>" <?= (bool) $s['is_active'] ? 'checked' : '' ?> class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                                <span class="font-semibold"><?= e($s['domain']) ?></span>
                                <span class="ml-auto text-xs text-slate-400"><?= (bool) $s['is_active'] ? 'Aktif' : 'Diarsipkan' ?> · <?= e(date('d M Y', strtotime((string) $s['created_at']))) ?></span>
                            </label>
                        <?php endforeach; ?>
                        <button type="submit" class="mt-2 rounded-xl bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700">Terapkan pilihan & arsipkan sisanya</button>
                    </form>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <div class="grid gap-6 lg:grid-cols-3">
        <!-- Daftar domain -->
        <div class="space-y-4 lg:col-span-2">
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="text-lg font-bold tracking-tight">Domain Anda</h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400"><?= $activeCount ?> aktif dari batas <?= $maxSites ?> · <?= e($plan['name']) ?></p>
                </div>
                <span class="rounded-lg bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300">site_key 16 karakter</span>
            </div>

            <?php if (!$sites): ?>
                <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center dark:border-slate-700 dark:bg-slate-900">
                    <div class="text-3xl">🌐</div>
                    <h3 class="mt-3 font-bold">Belum ada domain</h3>
                    <p class="mx-auto mt-1 max-w-sm text-sm text-slate-500 dark:text-slate-400">Tambahkan domain pertama Anda di formulir sebelah kanan, lalu pasang snippet di tag <code>&lt;head&gt;</code> situs tersebut.</p>
                </div>
            <?php endif; ?>

            <?php foreach ($sites as $s): ?>
                <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <div class="flex items-center gap-2.5">
                                <h3 class="text-base font-bold"><?= e($s['domain']) ?></h3>
                                <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold <?= (bool) $s['is_active'] ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-500 dark:bg-slate-800' ?>"><?= (bool) $s['is_active'] ? 'Aktif' : 'Diarsipkan' ?></span>
                            </div>
                            <p class="mt-1 text-xs text-slate-400">Zona waktu: <?= e($s['timezone']) ?> · Key: <code class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] dark:bg-slate-800"><?= e($s['site_key']) ?></code></p>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <?php if ((bool) $s['is_active']): ?>
                                <button type="button" data-copy="<?= e(Sites::snippet($s)) ?>" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">Salin Snippet</button>
                            <?php endif; ?>
                            <details class="relative">
                                <summary class="cursor-pointer list-none rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800">Kelola ▾</summary>
                                <div class="absolute right-0 z-10 mt-2 w-56 rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl dark:border-slate-700 dark:bg-slate-800">
                                    <form method="post"><input type="hidden" name="action" value="<?= (bool) $s['is_active'] ? 'site_archive' : 'site_activate' ?>"><input type="hidden" name="site_id" value="<?= (int) $s['id'] ?>"><input type="hidden" name="_back" value="domains"><?= csrf_field() ?>
                                        <button type="submit" class="w-full rounded-lg px-3 py-2 text-left text-xs hover:bg-slate-100 dark:hover:bg-slate-700"><?= (bool) $s['is_active'] ? 'Arsipkan domain' : 'Aktifkan kembali' ?></button>
                                    </form>
                                    <form method="post" onsubmit="return confirm('Hapus domain ini beserta seluruh datanya secara permanen?')"><input type="hidden" name="action" value="site_delete"><input type="hidden" name="site_id" value="<?= (int) $s['id'] ?>"><input type="hidden" name="_back" value="domains"><?= csrf_field() ?>
                                        <button type="submit" class="w-full rounded-lg px-3 py-2 text-left text-xs text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/40">Hapus permanen</button>
                                    </form>
                                </div>
                            </details>
                        </div>
                    </div>
                    <?php if ((bool) $s['is_active']): ?>
                        <div class="mt-4 rounded-xl bg-slate-950 p-3 dark:bg-slate-950">
                            <code class="block break-all text-[11px] leading-relaxed text-indigo-300" id="snippet-<?= (int) $s['id'] ?>"><?= e(Sites::snippet($s)) ?></code>
                        </div>
                        <?php if (!empty($user['self_exclude'])): ?>
                            <div class="mt-3 rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-950/50">
                                <div class="text-[11px] font-semibold text-slate-500 dark:text-slate-400">Tag self-exclusion (pasang di browser pemilik situs ini):</div>
                                <code class="mt-1.5 block break-all text-[11px] text-slate-700 dark:text-slate-300"><?= e(Sites::optOutTag($s)) ?></code>
                                <button type="button" data-copy="<?= e(Sites::optOutTag($s)) ?>" class="mt-2 rounded-md border border-slate-200 px-2 py-1 text-[11px] font-medium hover:bg-white dark:border-slate-700">Salin tag opt-out</button>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>

        <!-- Sidebar kanan: tambah domain + self-exclusion + share links -->
        <div class="space-y-5">
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                <h2 class="text-sm font-bold">Tambah domain</h2>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Tanpa protokol, mis. <code>tokoanda.com</code></p>
                <form method="post" class="mt-4 space-y-3">
                    <?= csrf_field() ?><input type="hidden" name="action" value="site_create"><input type="hidden" name="_back" value="domains">
                    <div>
                        <label for="domain" class="mb-1 block text-xs font-medium">Domain</label>
                        <input id="domain" name="domain" type="text" required placeholder="contoh.com" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm outline-none focus:border-indigo-500 dark:border-slate-700 dark:bg-slate-950">
                    </div>
                    <div>
                        <label for="timezone" class="mb-1 block text-xs font-medium">Zona waktu</label>
                        <select id="timezone" name="timezone" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm outline-none focus:border-indigo-500 dark:border-slate-700 dark:bg-slate-950">
                            <?php foreach ($timezones as $tz): ?><option value="<?= e($tz) ?>" <?= $tz === 'Asia/Jakarta' ? 'selected' : '' ?>><?= e($tz) ?></option><?php endforeach; ?>
                            <?php if (!in_array((string) ($s['timezone'] ?? ''), $timezones, true)): ?>
                                <?php foreach ($sites as $sx): if (!in_array((string) $sx['timezone'], $timezones, true)): ?><option value="<?= e($sx['timezone']) ?>"><?= e($sx['timezone']) ?></option><?php endif; endforeach; ?>
                            <?php endif; ?>
                        </select>
                    </div>
                    <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700" <?= $activeCount >= $maxSites ? 'disabled' : '' ?>>+ Tambah domain</button>
                    <?php if ($activeCount >= $maxSites): ?><p class="text-[11px] text-amber-600 dark:text-amber-400">Batas domain aktif tercapai. Arsipkan atau upgrade paket.</p><?php endif; ?>
                </form>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-bold">Self-exclusion</h2>
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Abaikan kunjungan dari browser Anda sendiri agar data tidak tercemar.</p>
                    </div>
                    <form method="post">
                        <?= csrf_field() ?><input type="hidden" name="action" value="toggle_self_exclude"><input type="hidden" name="_back" value="domains"><input type="hidden" name="value" value="<?= !empty($user['self_exclude']) ? '0' : '1' ?>">
                        <button type="submit" role="switch" aria-checked="<?= !empty($user['self_exclude']) ? 'true' : 'false' ?>" class="relative h-6 w-11 shrink-0 rounded-full transition <?= !empty($user['self_exclude']) ? 'bg-indigo-600' : 'bg-slate-300 dark:bg-slate-700' ?>">
                            <span class="absolute left-0.5 top-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform <?= !empty($user['self_exclude']) ? 'translate-x-5' : '' ?>"></span>
                        </button>
                    </form>
                </div>
                <?php if (!empty($user['self_exclude'])): ?>
                    <p class="mt-3 rounded-lg bg-indigo-50 p-2.5 text-[11px] text-indigo-700 dark:bg-indigo-500/10 dark:text-indigo-300">Aktif ✓ Salin tag opt-out pada tiap domain di atas dan simpan di <code>&lt;head&gt;</code>. Collector memvalidasi token HMAC/DB sebelum mengabaikan event.</p>
                <?php endif; ?>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                <h2 class="text-sm font-bold">Share link read-only</h2>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400"><?= (int) $plan['share_links'] ?> link tersedia di paket <?= e($plan['name']) ?><?= Plans::allows((string) $user['plan_code'], 'watermark') ? ' (berwatermark)' : '' ?>.</p>
                <?php if ($shares): ?>
                    <div class="mt-3 space-y-2">
                        <?php foreach ($shares as $sh): ?>
                            <div class="flex items-center gap-2 rounded-lg border border-slate-200 px-2.5 py-2 text-xs dark:border-slate-800">
                                <div class="min-w-0 flex-1"><div class="truncate font-semibold"><?= e($sh['label']) ?></div><div class="truncate text-[10px] text-slate-400"><?= e($sh['domain']) ?></div></div>
                                <button type="button" data-copy="<?= e(from_url('share/' . $sh['token'])) ?>" class="rounded-md bg-slate-100 px-2 py-1 text-[11px] dark:bg-slate-800">Salin</button>
                                <form method="post"><input type="hidden" name="action" value="share_revoke"><input type="hidden" name="id" value="<?= (int) $sh['id'] ?>"><input type="hidden" name="_back" value="domains"><?= csrf_field() ?><button type="submit" class="text-rose-500 hover:text-rose-600" title="Cabut">✕</button></form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($sites && (int) $plan['share_links'] > 0): ?>
                    <form method="post" class="mt-3 flex gap-2">
                        <?= csrf_field() ?><input type="hidden" name="action" value="share_create"><input type="hidden" name="_back" value="domains">
                        <select name="site_id" required class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-xs dark:border-slate-700 dark:bg-slate-950">
                            <?php foreach ($sites as $s): if (!(bool) $s['is_active']) continue; ?><option value="<?= (int) $s['id'] ?>"><?= e($s['domain']) ?></option><?php endforeach; ?>
                        </select>
                        <button type="submit" class="rounded-lg bg-slate-900 px-2.5 py-1.5 text-xs font-semibold text-white dark:bg-indigo-600">+ Buat</button>
                    </form>
                <?php endif; ?>
            </section>
        </div>
    </div>
</div>
