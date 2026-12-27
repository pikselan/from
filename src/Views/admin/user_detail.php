<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array<string, mixed> $detail */
/** @var array{type: string, message: string}|null $flash */
/** @var string $csrfToken */

$tenant = $detail['user'];
$sub = $detail['subscription'];
$usage = $detail['usage'];
$plan = $detail['plan'];
$idr = static fn(int $n): string => 'Rp ' . number_format($n, 0, ',', '.');
$num = static fn(int|string $n): string => number_format((int) $n, 0, ',', '.');
$isAdminAccount = (int) $tenant['is_admin'] === 1;
$isActive = (string) $tenant['status'] === 'active';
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
        <a href="/admin/users" class="text-[11px] font-medium text-emerald-600 hover:text-emerald-700 dark:text-emerald-400">← Back to the list</a>
        <h1 class="mt-1 text-lg font-bold text-slate-900 dark:text-white">
            <?= Security::e((string) $tenant['name']) ?>
            <span class="ml-1 text-xs font-normal text-slate-400 dark:text-slate-500">#<?= (int) $tenant['id'] ?></span>
        </h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            <?= Security::e((string) $tenant['email']) ?> ·
            terdaftar <?= Security::e((string) $tenant['created_at']) ?> UTC ·
            email <?= $tenant['email_verified_at'] !== null ? 'terverifikasi' : 'belum terverifikasi' ?>
        </p>
    </div>
    <div class="flex flex-wrap gap-1.5">
        <span class="from-badge capitalize <?= $isActive ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300' : 'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-300' ?>">
            <?= Security::e((string) $tenant['status']) ?>
        </span>
        <span class="from-badge capitalize bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300"><?= $isAdminAccount ? 'unlimited' : Security::e((string) $tenant['plan_code']) ?></span>
        <?php if ($isAdminAccount): ?>
            <span class="from-badge bg-indigo-100 text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-300">superadmin</span>
        <?php endif; ?>
    </div>
</div>

<div class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
    <div class="from-card p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Subscription</div>
        <div class="mt-1 text-base font-bold capitalize text-slate-900 dark:text-white"><?= $isAdminAccount ? 'Unlimited' : Security::e((string) $sub['plan_code']) ?></div>
        <div class="text-[11px] text-slate-500 dark:text-slate-400">
            <?php if ($isAdminAccount): ?>
                superadmin · never billed, no limits
            <?php else: ?>
                <?= Security::e((string) $sub['status']) ?> · ends <?= Security::e((string) ($sub['current_period_end'] ?? '—')) ?>
            <?php endif; ?>
        </div>
    </div>
    <div class="from-card p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Pageview quota</div>
        <div class="mt-1 text-base font-bold tabular-nums text-slate-900 dark:text-white">
            <?= $num($usage['pageviews_count'] ?? 0) ?> <span class="text-xs font-normal text-slate-400">/ <?= $num($usage['quota_limit'] ?? 0) ?></span>
        </div>
        <div class="text-[11px] text-slate-500 dark:text-slate-400">quota status: <?= Security::e((string) ($usage['status'] ?? 'ok')) ?></div>
    </div>
    <div class="from-card p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Domains</div>
        <div class="mt-1 text-base font-bold tabular-nums text-slate-900 dark:text-white"><?= $num(count($detail['sites'])) ?></div>
        <div class="text-[11px] text-slate-500 dark:text-slate-400">maks <?= (int) ($plan['max_sites'] ?? 0) === 0 ? 'unlimited' : (int) $plan['max_sites'] ?> · <?= $num(count($detail['api_keys'])) ?> API key</div>
    </div>
    <div class="from-card p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Total paid</div>
        <div class="mt-1 text-base font-bold tabular-nums text-slate-900 dark:text-white">
            <?php
            $paidTotal = 0;
            foreach ($detail['payments'] as $payment) {
                if ((string) $payment['status'] === 'paid') {
                    $paidTotal += (int) $payment['amount'];
                }
            }
            echo $idr($paidTotal);
            ?>
        </div>
        <div class="text-[11px] text-slate-500 dark:text-slate-400"><?= $num(count($detail['payments'])) ?> recent transactions</div>
    </div>
</div>

<div class="mb-4 grid gap-4 lg:grid-cols-3">
    <div class="from-card p-4">
        <h2 class="mb-2 text-sm font-semibold text-slate-900 dark:text-white">Account status</h2>
        <p class="mb-3 text-[11px] text-slate-500 dark:text-slate-400">
            Menangguhkan akun langsung memblokir login, sesi berikutnya, dan mencabut seluruh API key.
        </p>
        <div class="flex flex-wrap gap-2">
            <?php foreach (['active', 'suspended'] as $statusOption): ?>
                <form method="post" action="/admin/users/<?= (int) $tenant['id'] ?>/status" class="inline">
                    <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                    <input type="hidden" name="status" value="<?= $statusOption ?>">
                    <button type="submit" class="<?= $statusOption === 'suspended' ? 'from-btn-danger' : 'from-btn-primary' ?> py-1.5 text-xs"
                        <?= (string) $tenant['status'] === $statusOption ? 'disabled' : '' ?>>
                        <?= $statusOption === 'suspended' ? 'Tangguhkan' : 'Aktifkan' ?>
                    </button>
                </form>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="from-card p-4">
        <h2 class="mb-2 text-sm font-semibold text-slate-900 dark:text-white">Subscription plan</h2>
        <?php if ($isAdminAccount): ?>
            <p class="mb-3 text-[11px] text-slate-500 dark:text-slate-400">
                Akun superadmin selalu memakai paket internal <strong>unlimited</strong> (lebih tinggi dari Premium)
                dan tidak pernah menerima tagihan bulanan. Cabut hak superadmin dulu untuk mengatur paketnya.
            </p>
        <?php else: ?>
        <p class="mb-3 text-[11px] text-slate-500 dark:text-slate-400">
            Perubahan manual dipakai setelah verifikasi transfer/QRIS.
        </p>
        <form method="post" action="/admin/users/<?= (int) $tenant['id'] ?>/plan" class="flex items-end gap-2">
            <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
            <select name="plan" class="from-input py-1.5 text-xs">
                <?php foreach (['free', 'starter', 'premium'] as $planCode): ?>
                    <option value="<?= $planCode ?>" <?= (string) $tenant['plan_code'] === $planCode ? 'selected' : '' ?>><?= ucfirst($planCode) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="from-btn-primary py-1.5 text-xs">Save</button>
        </form>
        <?php endif; ?>
    </div>

    <div class="from-card p-4">
        <h2 class="mb-2 text-sm font-semibold text-slate-900 dark:text-white">Superadmin rights</h2>
        <p class="mb-3 text-[11px] text-slate-500 dark:text-slate-400">
            Beri akses ke konsol /admin. Minimal satu superadmin aktif harus tersisa.
        </p>
        <form method="post" action="/admin/users/<?= (int) $tenant['id'] ?>/admin" class="inline">
            <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
            <input type="hidden" name="grant" value="<?= $isAdminAccount ? '0' : '1' ?>">
            <button type="submit" class="<?= $isAdminAccount ? 'from-btn-danger' : 'from-btn-secondary' ?> py-1.5 text-xs">
                <?= $isAdminAccount ? 'Cabut superadmin' : 'Jadikan superadmin' ?>
            </button>
        </form>
    </div>
</div>

<div class="from-card mb-4 overflow-x-auto p-4">
    <h2 class="mb-3 text-sm font-semibold text-slate-900 dark:text-white">Domains (<?= count($detail['sites']) ?>)</h2>
    <div class="-mx-1 overflow-x-auto pb-1">
        <table class="w-full text-left text-xs min-w-[26rem]">
        <thead>
        <tr class="text-[11px] uppercase tracking-wider text-slate-400 dark:text-slate-500">
            <th class="py-2 pr-3">Domain</th>
            <th class="py-2 pr-3">Status</th>
            <th class="py-2 pr-3">Total events</th>
            <th class="py-2 pr-3">Archive note</th>
            <th class="py-2">Action</th>
        </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
        <?php if ($detail['sites'] === []): ?>
            <tr><td colspan="5" class="py-5 text-center text-slate-500 dark:text-slate-400">This tenant has not registered any domain.</td></tr>
        <?php endif; ?>
        <?php foreach ($detail['sites'] as $site): ?>
            <?php $locked = (int) $site['is_locked'] === 1; ?>
            <tr>
                <td class="py-2.5 pr-3 font-medium text-slate-900 dark:text-white"><?= Security::e((string) $site['domain']) ?></td>
                <td class="py-2.5 pr-3">
                    <?php if ($locked): ?>
                        <span class="from-badge bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300">locked</span>
                    <?php elseif ((int) $site['is_active'] === 1): ?>
                        <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300">active</span>
                    <?php else: ?>
                        <span class="from-badge bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">inactive</span>
                    <?php endif; ?>
                </td>
                <td class="py-2.5 pr-3 tabular-nums"><?= $num($site['events_total']) ?></td>
                <td class="py-2.5 pr-3 text-[11px] text-slate-500 dark:text-slate-400"><?= Security::e((string) ($site['archive_reason'] ?? '—')) ?></td>
                <td class="py-2.5">
                    <?php if ($locked): ?>
                        <form method="post" action="/admin/sites/<?= (int) $site['id'] ?>/unlock" class="inline">
                            <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                            <button type="submit" class="from-btn-secondary py-1 text-[11px]">Unlock</button>
                        </form>
                    <?php else: ?>
                        <form method="post" action="/admin/sites/<?= (int) $site['id'] ?>/lock" class="inline-flex items-center gap-1">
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

<div class="grid gap-4 lg:grid-cols-2">
    <div class="from-card overflow-x-auto p-4">
        <h2 class="mb-3 text-sm font-semibold text-slate-900 dark:text-white">Latest payments</h2>
        <div class="-mx-1 overflow-x-auto pb-1">
            <table class="w-full text-left text-xs min-w-[26rem]">
            <thead>
            <tr class="text-[11px] uppercase tracking-wider text-slate-400 dark:text-slate-500">
                <th class="py-2 pr-3">Reference</th>
                <th class="py-2 pr-3">Amount</th>
                <th class="py-2 pr-3">Status</th>
                <th class="py-2">Date</th>
            </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
            <?php if ($detail['payments'] === []): ?>
                <tr><td colspan="4" class="py-5 text-center text-slate-500 dark:text-slate-400">Belum ada transaksi.</td></tr>
            <?php endif; ?>
            <?php foreach ($detail['payments'] as $payment): ?>
                <tr>
                    <td class="py-2.5 pr-3 font-mono text-[11px]"><?= Security::e((string) $payment['reference_id']) ?></td>
                    <td class="py-2.5 pr-3 tabular-nums"><?= Security::e($idr((int) $payment['amount'])) ?></td>
                    <td class="py-2.5 pr-3">
                        <span class="from-badge <?= (string) $payment['status'] === 'paid'
                            ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300'
                            : 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300' ?>">
                            <?= Security::e((string) $payment['status']) ?>
                        </span>
                    </td>
                    <td class="py-2.5 text-slate-500 dark:text-slate-400"><?= Security::e((string) $payment['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

    <div class="from-card overflow-x-auto p-4">
        <h2 class="mb-3 text-sm font-semibold text-slate-900 dark:text-white">Latest audit</h2>
        <div class="-mx-1 overflow-x-auto pb-1">
            <table class="w-full text-left text-xs min-w-[26rem]">
            <thead>
            <tr class="text-[11px] uppercase tracking-wider text-slate-400 dark:text-slate-500">
                <th class="py-2 pr-3">Action</th>
                <th class="py-2 pr-3">IP</th>
                <th class="py-2">Time</th>
            </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
            <?php if ($detail['audit'] === []): ?>
                <tr><td colspan="3" class="py-5 text-center text-slate-500 dark:text-slate-400">No activity yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($detail['audit'] as $entry): ?>
                <tr>
                    <td class="py-2 pr-3 font-mono text-[11px]"><?= Security::e((string) $entry['action']) ?></td>
                    <td class="py-2 pr-3 text-slate-500 dark:text-slate-400"><?= Security::e((string) $entry['ip_address']) ?></td>
                    <td class="py-2 text-slate-500 dark:text-slate-400"><?= Security::e((string) $entry['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
