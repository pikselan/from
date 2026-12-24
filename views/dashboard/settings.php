<?php
use From\Database;
/** @var array $user */
$logs = Database::all('SELECT * FROM audit_logs WHERE user_id = ? ORDER BY created_at DESC LIMIT 40', [(int) $user['id']]);
$keys = Database::all('SELECT id, name, last_used_at, created_at FROM api_keys WHERE user_id = ? AND revoked_at IS NULL ORDER BY created_at DESC', [(int) $user['id']]);
$teams = Database::all('SELECT tm.*, u.name, u.email FROM team_members tm JOIN users u ON u.id = tm.member_user_id WHERE tm.owner_user_id = ? ORDER BY tm.created_at DESC', [(int) $user['id']]);
$isPremium = \From\Plans::allows((string) $user['plan_code'], 'read_api');
?>
<div class="grid gap-6 lg:grid-cols-2">
    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-base font-bold">Profil akun</h2>
        <dl class="mt-4 space-y-3 text-sm">
            <div class="flex justify-between border-b border-slate-100 pb-2 dark:border-slate-800"><dt class="text-slate-500">Nama</dt><dd class="font-semibold"><?= e($user['name']) ?></dd></div>
            <div class="flex justify-between border-b border-slate-100 pb-2 dark:border-slate-800"><dt class="text-slate-500">Email</dt><dd class="font-semibold"><?= e($user['email']) ?></dd></div>
            <div class="flex justify-between border-b border-slate-100 pb-2 dark:border-slate-800"><dt class="text-slate-500">Paket</dt><dd class="font-semibold"><?= e($user['plan']['name']) ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-500">Dibuat</dt><dd class="font-semibold"><?= e(date('d M Y', strtotime((string) $user['created_at']))) ?></dd></div>
        </dl>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-base font-bold">Ganti kata sandi</h2>
        <form method="post" class="mt-4 space-y-3">
            <?= csrf_field() ?><input type="hidden" name="action" value="change_password"><input type="hidden" name="_back" value="settings">
            <input name="current_password" type="password" required autocomplete="current-password" placeholder="Kata sandi saat ini" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm outline-none focus:border-indigo-500 dark:border-slate-700 dark:bg-slate-950">
            <input name="new_password" type="password" required minlength="8" autocomplete="new-password" placeholder="Kata sandi baru (min. 8)" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm outline-none focus:border-indigo-500 dark:border-slate-700 dark:bg-slate-950">
            <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Perbarui kata sandi</button>
        </form>
    </section>

    <?php if ($isPremium): ?>
    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-base font-bold">Read-only API Key (Premium)</h2>
        <p class="mt-1 text-xs text-slate-500">Gunakan header <code>Authorization: Bearer &lt;key&gt;</code> pada <code>/api/stats.php</code>, <code>/api/sites.php</code>, <code>/api/audits.php</code>, <code>/api/uptime.php</code>. Hanya hash SHA-256 yang disimpan.</p>
        <form method="post" class="mt-4 flex gap-2">
            <?= csrf_field() ?><input type="hidden" name="action" value="api_key_create"><input type="hidden" name="_back" value="settings">
            <input name="name" required maxlength="100" placeholder="Label key (mis. BI Dashboard)" class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs dark:border-slate-700 dark:bg-slate-950">
            <button type="submit" class="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white">+ Buat</button>
        </form>
        <?php if ($keys): ?>
            <ul class="mt-3 divide-y divide-slate-100 text-xs dark:divide-slate-800">
                <?php foreach ($keys as $k): ?><li class="flex items-center justify-between py-2"><div><div class="font-semibold"><?= e($k['name']) ?></div><div class="text-[11px] text-slate-400">Dibuat <?= e($k['created_at']) ?> · Pakai terakhir <?= e($k['last_used_at'] ?: '—') ?></div></div><form method="post"><input type="hidden" name="action" value="api_key_revoke"><input type="hidden" name="id" value="<?= (int) $k['id'] ?>"><input type="hidden" name="_back" value="settings"><?= csrf_field() ?><button type="submit" class="text-rose-500 hover:text-rose-600">Cabut</button></form></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-base font-bold">Tim / Multi-user (Premium)</h2>
        <p class="mt-1 text-xs text-slate-500">Undang pengguna From lain sebagai viewer/analyst pada data Anda (akses baca saja).</p>
        <form method="post" class="mt-4 space-y-2">
            <?= csrf_field() ?><input type="hidden" name="action" value="team_add"><input type="hidden" name="_back" value="settings">
            <input name="email" type="email" required placeholder="email@anggota.com" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs dark:border-slate-700 dark:bg-slate-950">
            <select name="role" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs dark:border-slate-700 dark:bg-slate-950"><option value="viewer">Viewer</option><option value="analyst">Analyst</option></select>
            <button type="submit" class="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white">+ Tambah anggota</button>
        </form>
        <?php if ($teams): ?><ul class="mt-3 divide-y divide-slate-100 text-xs dark:divide-slate-800">
            <?php foreach ($teams as $tm): ?><li class="flex justify-between py-2"><span><?= e($tm['name']) ?> <span class="text-slate-400">(<?= e($tm['email']) ?>)</span></span><form method="post"><input type="hidden" name="action" value="team_remove"><input type="hidden" name="id" value="<?= (int) $tm['id'] ?>"><input type="hidden" name="_back" value="settings"><?= csrf_field() ?><button type="submit" class="text-rose-500">Hapus</button></form></li><?php endforeach; ?>
        </ul><?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900 lg:col-span-2">
        <div class="flex items-center justify-between">
            <div><h2 class="text-base font-bold">Audit Log</h2><p class="text-xs text-slate-500 dark:text-slate-400">Pencatatan aksi krusial (40 terbaru). IP disimpan sebagai hash harian.</p></div>
        </div>
        <?php if (!$logs): ?>
            <p class="mt-5 rounded-xl border border-dashed border-slate-200 p-6 text-center text-sm text-slate-400 dark:border-slate-800">Belum ada aktivitas tercatat.</p>
        <?php else: ?>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-slate-200 text-slate-400 dark:border-slate-800"><tr><th class="py-2 pr-4">Waktu (UTC)</th><th class="py-2 pr-4">Aksi</th><th class="py-2">Detail</th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <?php foreach ($logs as $l): ?>
                            <tr><td class="whitespace-nowrap py-2.5 pr-4 text-slate-500"><?= e($l['created_at']) ?></td><td class="py-2.5 pr-4 font-semibold"><?= e($l['action']) ?></td><td class="py-2.5 text-slate-500 break-all"><?= e(substr((string) $l['meta_json'], 0, 180)) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
