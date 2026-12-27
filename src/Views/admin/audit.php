<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array{q: string, page: int} $filters */
/** @var array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per_page: int} $result */
/** @var array{type: string, message: string}|null $flash */
/** @var string $csrfToken */

$num = static fn(int|string $n): string => number_format((int) $n, 0, ',', '.');
?>

<?php if ($flash !== null): ?>
    <div class="mb-5 rounded-lg px-4 py-3 text-sm <?= $flash['type'] === 'ok'
        ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300'
        : 'bg-rose-50 text-rose-800 dark:bg-rose-950/40 dark:text-rose-300' ?>">
        <?= Security::e($flash['message']) ?>
    </div>
<?php endif; ?>

<div class="mb-4 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h1 class="text-lg font-bold text-slate-900 dark:text-white">Audit log</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400"><?= $num($result['total']) ?> entries · IPs masked for privacy · page <?= (int) $result['page'] ?> / <?= (int) $result['pages'] ?></p>
    </div>
    <form method="get" action="/admin/audit" class="flex items-end gap-2">
        <div>
            <label for="q" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Search action / email</label>
            <input id="q" type="search" name="q" value="<?= Security::e($filters['q']) ?>" placeholder="admin. atau email" class="from-input py-1.5 text-xs">
        </div>
        <button type="submit" class="from-btn-primary py-1.5 text-xs">Search</button>
        <a href="/admin/audit" class="from-btn-secondary py-1.5 text-xs">Reset</a>
    </form>
</div>

<div class="from-card overflow-x-auto p-4">
    <div class="-mx-1 overflow-x-auto pb-1">
        <table class="w-full text-left text-xs min-w-[26rem]">
        <thead>
        <tr class="text-[11px] uppercase tracking-wider text-slate-400 dark:text-slate-500">
            <th class="py-2 pr-3">Time</th>
            <th class="py-2 pr-3">Actor</th>
            <th class="py-2 pr-3">Action</th>
            <th class="py-2 pr-3">IP</th>
            <th class="py-2">Metadata</th>
        </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
        <?php if ($result['rows'] === []): ?>
            <tr><td colspan="5" class="py-6 text-center text-slate-500 dark:text-slate-400">No matching entries.</td></tr>
        <?php endif; ?>
        <?php foreach ($result['rows'] as $row): ?>
            <tr>
                <td class="py-2.5 pr-3 text-slate-500 dark:text-slate-400"><?= Security::e((string) $row['created_at']) ?></td>
                <td class="py-2.5 pr-3">
                    <?php if ($row['user_id'] !== null): ?>
                        <a href="/admin/users/<?= (int) $row['user_id'] ?>" class="text-emerald-600 hover:text-emerald-700 dark:text-emerald-400"><?= Security::e((string) ($row['user_email'] ?? '—')) ?></a>
                    <?php else: ?>
                        <span class="text-slate-500 dark:text-slate-400">system</span>
                    <?php endif; ?>
                </td>
                <td class="py-2.5 pr-3 font-mono text-[11px]"><?= Security::e((string) $row['action']) ?></td>
                <td class="py-2.5 pr-3 text-slate-500 dark:text-slate-400"><?= Security::e((string) $row['ip_address']) ?></td>
                <td class="py-2.5 max-w-md truncate font-mono text-[11px] text-slate-500 dark:text-slate-400"><?= Security::e((string) ($row['meta_json'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<?php if ($result['pages'] > 1): ?>
    <div class="mt-4 flex items-center gap-2 text-xs">
        <?php if ($result['page'] > 1): ?>
            <a href="/admin/audit?page=<?= (int) ($result['page'] - 1) ?><?= $filters['q'] !== '' ? '&q=' . rawurlencode($filters['q']) : '' ?>" class="from-btn-secondary py-1">← Sebelumnya</a>
        <?php endif; ?>
        <span class="text-slate-500 dark:text-slate-400">Halaman <?= (int) $result['page'] ?> / <?= (int) $result['pages'] ?></span>
        <?php if ($result['page'] < $result['pages']): ?>
            <a href="/admin/audit?page=<?= (int) ($result['page'] + 1) ?><?= $filters['q'] !== '' ? '&q=' . rawurlencode($filters['q']) : '' ?>" class="from-btn-secondary py-1">Berikutnya →</a>
        <?php endif; ?>
    </div>
<?php endif; ?>
