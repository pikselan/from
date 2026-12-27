<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array{q: string, plan: string, status: string, page: int} $filters */
/** @var array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per_page: int} $result */
/** @var array{type: string, message: string}|null $flash */
/** @var string $csrfToken */

$num = static fn(int|string $n): string => number_format((int) $n, 0, ',', '.');
$query = static function (array $overrides = []) use ($filters): string {
    $base = array_filter([
        'q' => $filters['q'],
        'plan' => $filters['plan'],
        'status' => $filters['status'],
    ], static fn(string $v): bool => $v !== '');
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
        <h1 class="text-lg font-bold text-slate-900 dark:text-white">Users &amp; tenants</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400"><?= $num($result['total']) ?> registered accounts · page <?= (int) $result['page'] ?> of <?= (int) $result['pages'] ?></p>
    </div>
    <form method="get" action="/admin/users" class="flex flex-wrap items-end gap-2">
        <div>
            <label for="q" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Search</label>
            <input id="q" type="search" name="q" value="<?= Security::e($filters['q']) ?>" placeholder="email or name" class="from-input py-1.5 text-xs">
        </div>
        <div>
            <label for="plan" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Plan</label>
            <select id="plan" name="plan" class="from-input py-1.5 text-xs">
                <option value="">All</option>
                <?php foreach (['free', 'starter', 'premium'] as $planCode): ?>
                    <option value="<?= $planCode ?>" <?= $filters['plan'] === $planCode ? 'selected' : '' ?>><?= ucfirst($planCode) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="status" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Status</label>
            <select id="status" name="status" class="from-input py-1.5 text-xs">
                <option value="">All</option>
                <?php foreach (['active', 'suspended', 'pending'] as $statusCode): ?>
                    <option value="<?= $statusCode ?>" <?= $filters['status'] === $statusCode ? 'selected' : '' ?>><?= ucfirst($statusCode) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="from-btn-primary py-1.5 text-xs">Apply</button>
        <a href="/admin/users" class="from-btn-secondary py-1.5 text-xs">Reset</a>
    </form>
</div>

<div class="from-card overflow-x-auto p-4">
    <div class="-mx-1 overflow-x-auto pb-1">
        <table class="w-full text-left text-xs min-w-[26rem]">
        <thead>
        <tr class="text-[11px] uppercase tracking-wider text-slate-400 dark:text-slate-500">
            <th class="py-2 pr-3">Tenant</th>
            <th class="py-2 pr-3">Plan</th>
            <th class="py-2 pr-3">Status</th>
            <th class="py-2 pr-3">Domain</th>
            <th class="py-2 pr-3">Events 7d</th>
            <th class="py-2 pr-3">Last login</th>
            <th class="py-2 pr-3">Action</th>
        </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
        <?php if ($result['rows'] === []): ?>
            <tr><td colspan="7" class="py-6 text-center text-slate-500 dark:text-slate-400">No accounts match the filter.</td></tr>
        <?php endif; ?>
        <?php foreach ($result['rows'] as $row): ?>
            <tr>
                <td class="py-2.5 pr-3">
                    <a href="/admin/users/<?= (int) $row['id'] ?>" class="font-medium text-slate-900 hover:text-emerald-600 dark:text-white dark:hover:text-emerald-400"><?= Security::e((string) $row['name']) ?></a>
                    <?php if ((int) $row['is_admin'] === 1): ?>
                        <span class="from-badge ml-1 bg-indigo-100 text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-300">admin</span>
                    <?php endif; ?>
                    <div class="text-[11px] text-slate-500 dark:text-slate-400"><?= Security::e((string) $row['email']) ?></div>
                </td>
                <td class="py-2.5 pr-3 capitalize font-medium"><?= Security::e((string) $row['plan_code']) ?></td>
                <td class="py-2.5 pr-3">
                    <span class="from-badge <?= (string) $row['status'] === 'active'
                        ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300'
                        : 'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-300' ?>">
                        <?= Security::e((string) $row['status']) ?>
                    </span>
                </td>
                <td class="py-2.5 pr-3 tabular-nums">
                    <?= $num($row['sites_count']) ?><?php if ((int) $row['sites_locked'] > 0): ?>
                        <span class="text-[11px] text-amber-600 dark:text-amber-400">(<?= $num($row['sites_locked']) ?> locked)</span>
                    <?php endif; ?>
                </td>
                <td class="py-2.5 pr-3 tabular-nums"><?= $num($row['events_7d']) ?></td>
                <td class="py-2.5 pr-3 text-slate-500 dark:text-slate-400"><?= Security::e((string) ($row['last_login'] ?? '—')) ?></td>
                <td class="py-2.5 pr-3">
                    <div class="flex items-center gap-1.5">
                        <a href="/admin/users/<?= (int) $row['id'] ?>" class="from-btn-secondary py-1 text-[11px]">Details</a>
                        <?php if ((string) $row['status'] === 'active'): ?>
                            <form method="post" action="/admin/users/<?= (int) $row['id'] ?>/status" class="inline">
                                <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                                <input type="hidden" name="status" value="suspended">
                                <button type="submit" class="from-btn-danger py-1 text-[11px]">Suspend</button>
                            </form>
                        <?php else: ?>
                            <form method="post" action="/admin/users/<?= (int) $row['id'] ?>/status" class="inline">
                                <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                                <input type="hidden" name="status" value="active">
                                <button type="submit" class="from-btn-secondary py-1 text-[11px]">Activate</button>
                            </form>
                        <?php endif; ?>
                    </div>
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
            <a href="/admin/users<?= Security::e($query(['page' => $result['page'] - 1])) ?>" class="from-btn-secondary py-1">← Previous</a>
        <?php endif; ?>
        <span class="text-slate-500 dark:text-slate-400">Page <?= (int) $result['page'] ?> / <?= (int) $result['pages'] ?></span>
        <?php if ($result['page'] < $result['pages']): ?>
            <a href="/admin/users<?= Security::e($query(['page' => $result['page'] + 1])) ?>" class="from-btn-secondary py-1">Next →</a>
        <?php endif; ?>
    </div>
<?php endif; ?>
