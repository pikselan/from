<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array{status: string, q: string, page: int} $filters */
/** @var array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per_page: int, summary: array<string, int>} $result */
/** @var array{type: string, message: string}|null $flash */
/** @var string $csrfToken */

$idr = static fn(int $n): string => 'Rp ' . number_format($n, 0, ',', '.');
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
        <h1 class="text-lg font-bold text-slate-900 dark:text-white">Payments</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400"><?= $num($result['total']) ?> transactions · page <?= (int) $result['page'] ?> of <?= (int) $result['pages'] ?></p>
    </div>
    <form method="get" action="/admin/payments" class="flex items-end gap-2">
        <div>
            <label for="status" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Status</label>
            <select id="status" name="status" class="from-input py-1.5 text-xs">
                <option value="">All</option>
                <?php foreach (['pending', 'paid', 'failed', 'refunded'] as $statusCode): ?>
                    <option value="<?= $statusCode ?>" <?= $filters['status'] === $statusCode ? 'selected' : '' ?>><?= ucfirst($statusCode) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="q" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Search</label>
            <input id="q" type="search" name="q" value="<?= Security::e($filters['q'] ?? '') ?>" placeholder="reference / email" class="from-input py-1.5 text-xs">
        </div>
        <button type="submit" class="from-btn-primary py-1.5 text-xs">Apply</button>
        <a href="/admin/payments" class="from-btn-secondary py-1.5 text-xs">Reset</a>
    </form>
</div>

<div class="mb-4 grid gap-3 sm:grid-cols-3">
    <div class="from-card p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Total paid</div>
        <div class="mt-1 text-base font-bold tabular-nums text-slate-900 dark:text-white"><?= Security::e($idr((int) $result['summary']['paid_total'])) ?></div>
    </div>
    <div class="from-card p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">Awaiting verification</div>
        <div class="mt-1 text-base font-bold tabular-nums text-slate-900 dark:text-white"><?= Security::e($idr((int) $result['summary']['pending_total'])) ?></div>
        <div class="text-[11px] text-slate-500 dark:text-slate-400"><?= $num($result['summary']['pending_count']) ?> transactions</div>
    </div>
    <div class="from-card p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">How to verify</div>
        <div class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">
            Verifikasi otomatis lewat webhook gateway (HMAC) atau ubah paket manual dari halaman detail tenant setelah transfer dikonfirmasi.
        </div>
    </div>
</div>

<div class="from-card overflow-x-auto p-4">
    <div class="-mx-1 overflow-x-auto pb-1">
        <table class="w-full text-left text-xs min-w-[26rem]">
        <thead>
        <tr class="text-[11px] uppercase tracking-wider text-slate-400 dark:text-slate-500">
            <th class="py-2 pr-3">Reference</th>
            <th class="py-2 pr-3">Tenant</th>
            <th class="py-2 pr-3">Plan</th>
            <th class="py-2 pr-3">Method</th>
            <th class="py-2 pr-3">Amount</th>
            <th class="py-2 pr-3">Status</th>
            <th class="py-2 pr-3">Date</th>
            <th class="py-2">Action</th>
        </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
        <?php if ($result['rows'] === []): ?>
            <tr><td colspan="8" class="py-6 text-center text-slate-500 dark:text-slate-400">No transactions yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($result['rows'] as $row): ?>
            <?php $statusValue = (string) $row['status']; ?>
            <tr>
                <td class="py-2.5 pr-3 font-mono text-[11px]"><?= Security::e((string) $row['reference_id']) ?></td>
                <td class="py-2.5 pr-3">
                    <?php if ($row['user_id'] !== null): ?>
                        <a href="/admin/users/<?= (int) $row['user_id'] ?>" class="text-emerald-600 hover:text-emerald-700 dark:text-emerald-400"><?= Security::e((string) ($row['user_email'] ?? '—')) ?></a>
                    <?php else: ?>
                        <span class="text-slate-500 dark:text-slate-400">—</span>
                    <?php endif; ?>
                </td>
                <td class="py-2.5 pr-3 capitalize"><?= Security::e((string) $row['plan_code']) ?></td>
                <td class="py-2.5 pr-3 font-mono text-[11px]"><?= Security::e((string) $row['payment_method']) ?></td>
                <td class="py-2.5 pr-3 tabular-nums"><?= Security::e($idr((int) $row['amount'])) ?></td>
                <td class="py-2.5 pr-3">
                    <span class="from-badge <?= $statusValue === 'paid'
                        ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300'
                        : ($statusValue === 'pending'
                            ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300'
                            : 'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-300') ?>">
                        <?= Security::e($statusValue) ?>
                    </span>
                </td>
                <td class="py-2.5 pr-3 text-slate-500 dark:text-slate-400"><?= Security::e((string) $row['created_at']) ?></td>
                <td class="py-2.5">
                    <div class="flex flex-wrap items-center gap-1">
                        <?php if ($statusValue !== 'paid'): ?>
                            <form method="post" action="/admin/payments/<?= (int) $row['id'] ?>/paid" class="inline">
                                <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                                <button type="submit" class="from-btn-primary py-1 text-[11px]">Mark paid</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($statusValue !== 'pending'): ?>
                            <form method="post" action="/admin/payments/<?= (int) $row['id'] ?>/pending" class="inline">
                                <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                                <button type="submit" class="from-btn-secondary py-1 text-[11px]">Pending</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($statusValue !== 'failed'): ?>
                            <form method="post" action="/admin/payments/<?= (int) $row['id'] ?>/failed" class="inline">
                                <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                                <button type="submit" class="from-btn-danger py-1 text-[11px]">Failed</button>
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

<section class="from-card mt-4 p-4">
    <h2 class="mb-1 text-sm font-semibold text-slate-900 dark:text-white">Record a manual payment</h2>
    <p class="mb-3 text-[11px] text-slate-500 dark:text-slate-400">
        For a bank transfer / QRIS confirmed over WhatsApp or email. A <em>paid</em> status automatically
        activates the tenant plan when <code>payment.auto_activate_on_paid</code> is on.
    </p>
    <form method="post" action="/admin/payments/create" class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
        <div>
            <label class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500" for="pay-email">Tenant email</label>
            <input id="pay-email" type="email" name="user_email" required placeholder="tenant@domain.com" class="from-input w-full py-1.5 text-xs">
        </div>
        <div>
            <label class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500" for="pay-plan">Plan</label>
            <select id="pay-plan" name="plan_code" class="from-input py-1.5 text-xs">
                <option value="starter">Starter</option>
                <option value="premium">Premium</option>
                <option value="free">Free (no charge)</option>
            </select>
        </div>
        <div>
            <label class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500" for="pay-amount">Amount (0 = plan price)</label>
            <input id="pay-amount" type="number" name="amount" min="0" step="1000" value="0" class="from-input w-full py-1.5 text-xs">
        </div>
        <div>
            <label class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500" for="pay-method">Method</label>
            <select id="pay-method" name="payment_method" class="from-input py-1.5 text-xs">
                <option value="manual_transfer">Bank transfer</option>
                <option value="qris_manual">QRIS</option>
                <option value="ewallet">E-wallet</option>
                <option value="cash">Cash</option>
            </select>
        </div>
        <div>
            <label class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500" for="pay-ref">Reference</label>
            <input id="pay-ref" type="text" name="reference_id" maxlength="100" placeholder="optional, unique" class="from-input w-full py-1.5 text-xs">
        </div>
        <div>
            <label class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500" for="pay-status">Status</label>
            <select id="pay-status" name="status" class="from-input py-1.5 text-xs">
                <option value="paid">Paid (activate plan)</option>
                <option value="pending">Pending (awaiting verification)</option>
                <option value="failed">Gagal</option>
            </select>
        </div>
        <div class="sm:col-span-2 lg:col-span-2">
            <label class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500" for="pay-notes">Catatan</label>
            <input id="pay-notes" type="text" name="notes" maxlength="250" placeholder="mis. transfer BCA 27 Des 2026, bukti via WhatsApp" class="from-input w-full py-1.5 text-xs">
        </div>
        <div class="flex items-end">
            <button type="submit" class="from-btn-primary py-1.5 text-xs">Simpan pembayaran</button>
        </div>
    </form>
</section>
