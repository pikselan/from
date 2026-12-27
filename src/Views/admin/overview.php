<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array<string, mixed> $stats */
/** @var array{type: string, message: string}|null $flash */

$idr = static fn(int $n): string => 'Rp ' . number_format($n, 0, ',', '.');
$num = static fn(int|string $n): string => number_format((int) $n, 0, ',', '.');

$cards = [
    ['label' => 'Total tenants', 'value' => $num($stats['users_total']), 'hint' => $num($stats['users_active']) . ' active · ' . $num($stats['users_suspended']) . ' suspended'],
    ['label' => 'New tenants', 'value' => $num($stats['users_new_7d']), 'hint' => 'last 7 days · ' . $num($stats['users_new_30d']) . ' in 30 days'],
    ['label' => 'Registered domains', 'value' => $num($stats['sites_total']), 'hint' => $num($stats['sites_active']) . ' active · ' . $num($stats['sites_locked']) . ' locked'],
    ['label' => 'Pageviews today', 'value' => $num($stats['pageviews_today']), 'hint' => $num($stats['pageviews_7d']) . ' in 7 days'],
    ['label' => 'Revenue this month', 'value' => $idr((int) $stats['revenue_month']), 'hint' => $num($stats['payments_pending']) . ' pending payments'],
    ['label' => 'Open uptime incidents', 'value' => $num($stats['incidents_open']), 'hint' => $num($stats['checks_24h']) . ' checks in 24h'],
];
?>

<?php if ($flash !== null): ?>
    <div class="mb-5 rounded-lg px-4 py-3 text-sm <?= $flash['type'] === 'ok'
        ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300'
        : 'bg-rose-50 text-rose-800 dark:bg-rose-950/40 dark:text-rose-300' ?>">
        <?= Security::e($flash['message']) ?>
    </div>
<?php endif; ?>

<h1 class="mb-1 text-lg font-bold text-slate-900 dark:text-white">Platform overview</h1>
<p class="mb-5 text-xs text-slate-500 dark:text-slate-400">
    Last event: <?= Security::e((string) $stats['last_event_at']) ?> UTC ·
    <?= $num($stats['share_links_active']) ?> active share links ·
    <?= $num($stats['audits_24h']) ?> SEO/security audits in 24h
</p>

<div class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
    <?php foreach ($cards as $card): ?>
        <div class="from-card p-4">
            <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500"><?= Security::e($card['label']) ?></div>
            <div class="mt-1 text-2xl font-bold tabular-nums text-slate-900 dark:text-white"><?= Security::e($card['value']) ?></div>
            <div class="mt-1 text-[11px] text-slate-500 dark:text-slate-400"><?= Security::e($card['hint']) ?></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="grid gap-4 lg:grid-cols-2">
    <div class="from-card p-4">
        <h2 class="mb-3 text-sm font-semibold text-slate-900 dark:text-white">Plan distribution</h2>
        <div class="-mx-1 overflow-x-auto pb-1">
            <table class="w-full text-left text-xs min-w-[26rem]">
            <thead>
            <tr class="text-[11px] uppercase tracking-wider text-slate-400 dark:text-slate-500">
                <th class="py-2 pr-3">Plan</th>
                <th class="py-2 pr-3">Tenants</th>
                <th class="py-2">Share</th>
            </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
            <?php foreach ($stats['plan_counts'] as $planCode => $count): ?>
                <?php $pct = $stats['users_total'] > 0 ? round(((int) $count / (int) $stats['users_total']) * 100, 1) : 0; ?>
                <tr>
                    <td class="py-2 pr-3 font-medium capitalize"><?= Security::e((string) $planCode) ?></td>
                    <td class="py-2 pr-3 tabular-nums"><?= $num($count) ?></td>
                    <td class="py-2">
                        <div class="flex items-center gap-2">
                            <div class="h-1.5 w-24 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                                <div class="h-full rounded-full bg-emerald-500" style="width: <?= $pct ?>%"></div>
                            </div>
                            <span class="tabular-nums text-slate-500 dark:text-slate-400"><?= $pct ?>%</span>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p class="mt-3 text-[11px] text-slate-500 dark:text-slate-400">
            <?= $num($stats['admins']) ?> active superadmin accounts.
        </p>
    </div>

    <div class="from-card p-4">
        <h2 class="mb-3 text-sm font-semibold text-slate-900 dark:text-white">Cron health</h2>
        <?php if ($stats['cron'] === []): ?>
            <p class="text-xs text-slate-500 dark:text-slate-400">No cron records yet. Run <code>php cron/run.php --module=all</code>.</p>
        <?php else: ?>
            <div class="-mx-1 overflow-x-auto pb-1">
                <table class="w-full text-left text-xs min-w-[26rem]">
                <thead>
                <tr class="text-[11px] uppercase tracking-wider text-slate-400 dark:text-slate-500">
                    <th class="py-2 pr-3">Task</th>
                    <th class="py-2 pr-3">Status</th>
                    <th class="py-2">Last run</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
                <?php foreach ($stats['cron'] as $task): ?>
                    <?php $status = (string) $task['last_status']; ?>
                    <tr>
                        <td class="py-2 pr-3 font-mono text-[11px]"><?= Security::e((string) $task['task_name']) ?></td>
                        <td class="py-2 pr-3">
                            <span class="from-badge <?= in_array($status, ['ok', 'success', 'never'], true)
                                ? 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300'
                                : 'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-300' ?>">
                                <?= Security::e($status) ?>
                            </span>
                        </td>
                        <td class="py-2 text-slate-500 dark:text-slate-400"><?= Security::e((string) ($task['last_run_at'] ?? '—')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="mt-4 flex flex-wrap gap-2 text-xs">
    <a href="/admin/users?status=suspended" class="from-btn-secondary">Suspended tenants</a>
    <a href="/admin/sites?status=locked" class="from-btn-secondary">Locked domains</a>
    <a href="/admin/payments?status=pending" class="from-btn-secondary">Pending payments</a>
    <a href="/admin/audit?q=admin." class="from-btn-secondary">Admin action trail</a>
</div>
