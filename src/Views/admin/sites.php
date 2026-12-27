<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array{q: string, status: string, page: int} $filters */
/** @var array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per_page: int} $result */
/** @var array{type: string, message: string}|null $flash */
/** @var string $csrfToken */

$num = static fn(int|string $n): string => number_format((int) $n, 0, ',', '.');
$query = static function (array $overrides = []) use ($filters): string {
    $base = array_filter(['q' => $filters['q'], 'status' => $filters['status']], static fn(string $v): bool => $v !== '');
    foreach ($overrides as $k => $v) {
        if ($v === '' || $v === null) {
            unset($base[$k]);
        } else {
            $base[$k] = (string) $v;
        }
    }
    return $base === [] ? '' : '?' . http_build_query($base);
};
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
        <h1 class="text-lg font-bold text-slate-900 dark:text-white">Registered domains</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400"><?= $num($result['total']) ?> domains · page <?= (int) $result['page'] ?> of <?= (int) $result['pages'] ?></p>
    </div>
    <form method="get" action="/admin/sites" class="flex flex-wrap items-end gap-2">
        <div>
            <label for="q" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Search</label>
            <input id="q" type="search" name="q" value="<?= Security::e($filters['q']) ?>" placeholder="domain or owner email" class="from-input py-1.5 text-xs">
        </div>
        <div>
            <label for="status" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Status</label>
            <select id="status" name="status" class="from-input py-1.5 text-xs">
                <option value="">All</option>
                <option value="active" <?= $filters['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                <option value="locked" <?= $filters['status'] === 'locked' ? 'selected' : '' ?>>Locked</option>
            </select>
        </div>
        <button type="submit" class="from-btn-primary py-1.5 text-xs">Apply</button>
        <a href="/admin/sites" class="from-btn-secondary py-1.5 text-xs">Reset</a>
    </form>
</div>

<div class="from-card overflow-x-auto p-4">
    <div class="-mx-1 overflow-x-auto pb-1">
        <table class="w-full text-left text-xs min-w-[26rem]">
        <thead>
        <tr class="text-[11px] uppercase tracking-wider text-slate-400 dark:text-slate-500">
            <th class="py-2 pr-3">Domain</th>
            <th class="py-2 pr-3">Owner</th>
            <th class="py-2 pr-3">Plan</th>
            <th class="py-2 pr-3">Status</th>
            <th class="py-2 pr-3">Events 7d</th>
            <th class="py-2 pr-3">Uptime</th>
            <th class="py-2">Action</th>
        </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
        <?php if ($result['rows'] === []): ?>
            <tr><td colspan="7" class="py-6 text-center text-slate-500 dark:text-slate-400">No matching domains.</td></tr>
        <?php endif; ?>
        <?php foreach ($result['rows'] as $row): ?>
            <?php $locked = (int) $row['is_locked'] === 1; ?>
            <tr>
                <td class="py-2.5 pr-3">
                    <div class="font-medium text-slate-900 dark:text-white"><?= Security::e((string) $row['domain']) ?></div>
                    <div class="text-[11px] text-slate-500 dark:text-slate-400"><?= Security::e((string) $row['name']) ?></div>
                </td>
                <td class="py-2.5 pr-3">
                    <a href="/admin/users/<?= (int) $row['user_id'] ?>" class="text-emerald-600 hover:text-emerald-700 dark:text-emerald-400"><?= Security::e((string) $row['user_email']) ?></a>
                </td>
                <td class="py-2.5 pr-3 capitalize"><?= Security::e((string) $row['plan_code']) ?></td>
                <td class="py-2.5 pr-3">
                    <?php if ($locked): ?>
                        <span class="from-badge bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300">locked</span>
                    <?php elseif ((int) $row['is_active'] === 1): ?>
                        <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300">active</span>
                    <?php else: ?>
                        <span class="from-badge bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">inactive</span>
                    <?php endif; ?>
                </td>
                <td class="py-2.5 pr-3 tabular-nums"><?= $num($row['events_7d']) ?></td>
                <td class="py-2.5 pr-3 text-[11px] text-slate-500 dark:text-slate-400"><?= (int) $row['uptime_enabled'] === 1 ? 'aktif' : '—' ?></td>
                <td class="py-2.5">
                    <?php if ($locked): ?>
                        <form method="post" action="/admin/sites/<?= (int) $row['id'] ?>/unlock" class="inline">
                            <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                            <button type="submit" class="from-btn-secondary py-1 text-[11px]">Unlock</button>
                        </form>
                    <?php else: ?>
                        <form method="post" action="/admin/sites/<?= (int) $row['id'] ?>/lock" class="inline-flex items-center gap-1">
                            <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                            <input type="text" name="reason" maxlength="180" placeholder="reason" class="from-input py-1 text-[11px]">
                            <button type="submit" class="from-btn-danger py-1 text-[11px]">Lock</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<?php if ($result['pages'] > 1): ?>
    <div class="mt-4 flex items-center gap-2 text-xs">
        <?php if ($result['page'] > 1): ?>
            <a href="/admin/sites<?= Security::e($query(['page' => $result['page'] - 1])) ?>" class="from-btn-secondary py-1">← Previous</a>
        <?php endif; ?>
        <span class="text-slate-500 dark:text-slate-400">Page <?= (int) $result['page'] ?> / <?= (int) $result['pages'] ?></span>
        <?php if ($result['page'] < $result['pages']): ?>
            <a href="/admin/sites<?= Security::e($query(['page' => $result['page'] + 1])) ?>" class="from-btn-secondary py-1">Next →</a>
        <?php endif; ?>
    </div>
<?php endif; ?>
