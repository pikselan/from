<?php

declare(strict_types=1);

use From\Core\Config;
use From\Core\Database;
use From\Core\Brand;
use From\Core\Security;

/** @var array<string, mixed> $user */
/** @var list<array<string, mixed>> $sites */
/** @var array<string, mixed> $plan */
/** @var array<string, mixed> $subscription */
/** @var array<string, mixed> $usage */
/** @var array<string, string> $paymentSettings */

$ownerId = (int) ($user['tenant_owner_id'] ?? $user['id']);
$csrfToken = Security::csrfToken();
$allPlans = Config::plans();
$currentPlanCode = (string) ($plan['code'] ?? 'free');
$subStatus = (string) ($subscription['status'] ?? 'active');
$renewalDate = (string) ($subscription['current_period_end'] ?? '-');
$graceUntil = $subscription['grace_until'] ?? null;

$quotaLimit = (int) ($usage['quota_limit'] ?? $plan['monthly_pageviews'] ?? 10000);
$usedPv = (int) ($usage['pageviews_count'] ?? 0);
$usagePct = $quotaLimit > 0 ? min(100, round(($usedPv / $quotaLimit) * 100, 1)) : 0;
$quotaStatus = (string) ($usage['status'] ?? 'ok');
$graceEndsAt = $usage['grace_ends_at'] ?? null;

$activeDomains = 0;
$lockedDomains = 0;
foreach ($sites as $s) {
    if (!empty($s['is_active']) && empty($s['is_locked'])) {
        $activeDomains++;
    } elseif (!empty($s['is_locked'])) {
        $lockedDomains++;
    }
}
$maxDomains = (int) ($plan['max_domains'] ?? 1);
$pendingSelection = (int) ($subscription['downgrade_pending_selection'] ?? 0) === 1;

$payments = Database::fetchAll(
    'SELECT id, amount, plan_code, payment_method, reference_id, status, notes, verified_at, created_at
     FROM payment_logs WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 25',
    [$ownerId]
);

$idr = static fn(int $n): string => $n === 0 ? 'Rp 0' : 'Rp ' . number_format($n, 0, ',', '.');
?>

<!-- Grace Period / Paused Status Banner -->
<?php if ($quotaStatus === 'grace' || $quotaStatus === 'paused'): ?>
    <div class="mb-6 rounded-xl border <?= $quotaStatus === 'paused' ? 'border-rose-300 bg-rose-50 text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200' : 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200' ?> p-4 text-sm">
        <div class="font-semibold">
            <?= $quotaStatus === 'paused' ? 'Pencatatan Dijeda Sementara (429 Quota Exceeded)' : 'Masa Tenggang (Grace Period) Kuota 100% Sedang Berjalan' ?>
        </div>
        <p class="mt-1 text-xs">
            <?php if ($quotaStatus === 'grace'): ?>
                Kuota bulanan telah mencapai 100%. Pencatatan tetap aktif hingga <strong><?= Security::e((string) $graceEndsAt) ?> UTC</strong>. Upgrade paket untuk menaikkan batas kuota secara instan.
            <?php else: ?>
                Masa grace period berakhir. Pencatatan dijeda sementara hingga Anda meng-upgrade paket ke Starter/Premium atau siklus bulan baru dimulai.
            <?php endif; ?>
        </p>
    </div>
<?php endif; ?>

<!-- Interactive Downgrade Domain Selection Panel (Invariant #6) -->
<?php if ($pendingSelection || $lockedDomains > 0): ?>
    <div id="downgradePanel" class="mb-6 from-card border-amber-300 bg-amber-50/50 p-5 dark:border-amber-800/70 dark:bg-amber-950/20 space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <div>
                <h2 class="text-base font-bold text-amber-900 dark:text-amber-200">Pilih Domain Aktif &amp; Arsipkan Sisanya (Aturan Downgrade)</h2>
                <p class="text-xs text-amber-800/90 dark:text-amber-300/90 mt-0.5">
                    Paket aktif Anda (<strong><?= Security::e((string) $plan['name']) ?></strong>) membatasi maksimal <strong><?= $maxDomains ?> domain aktif</strong>.
                    Secara deterministik domain terlama tetap aktif dan domain berlebih dikunci sementara. Anda dapat memilih hingga <strong><?= $maxDomains ?> domain</strong> yang ingin tetap aktif di bawah ini.
                </p>
            </div>
            <span class="from-badge bg-amber-200 text-amber-900 dark:bg-amber-900 dark:text-amber-200 shrink-0">
                Aktif: <?= $activeDomains ?> / <?= $maxDomains ?> &middot; Terkunci: <?= $lockedDomains ?>
            </span>
        </div>

        <form id="downgradeSelectForm" class="space-y-3">
            <div class="grid gap-2.5 sm:grid-cols-2">
                <?php foreach ($sites as $s): ?>
                    <?php $isKept = !empty($s['is_active']) && empty($s['is_locked']); ?>
                    <label class="flex items-start gap-3 rounded-xl border border-slate-200 bg-white p-3 cursor-pointer dark:border-slate-800 dark:bg-slate-900">
                        <input type="checkbox" name="keep_site_ids" value="<?= (int) $s['id'] ?>" <?= $isKept ? 'checked' : '' ?> class="mt-1 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                        <div class="min-w-0">
                            <div class="text-sm font-semibold text-slate-900 dark:text-white truncate"><?= Security::e((string) $s['domain']) ?></div>
                            <div class="text-[11px] text-slate-500 dark:text-slate-400">
                                <?php if ($isKept): ?>
                                    <span class="text-emerald-600 dark:text-emerald-400 font-medium">Aktif menerima tracking</span>
                                <?php else: ?>
                                    <span class="text-amber-600 dark:text-amber-400 font-medium"><?= Security::e((string) ($s['archive_reason'] ?? 'Terkunci / diarsipkan')) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="flex items-center gap-3">
                <button type="submit" class="from-btn-primary text-xs">Simpan Pilihan Domain Aktif</button>
                <a href="/app/sites" class="from-btn-ghost text-xs">Kelola Semua Domain</a>
            </div>
        </form>
    </div>
<?php endif; ?>

<!-- Current Subscription & Monthly Quota Summary -->
<div class="grid gap-5 lg:grid-cols-3 mb-6">
    <div class="from-card p-5 space-y-2">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-slate-500 dark:text-slate-400">Paket Saat Ini</span>
            <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300 uppercase"><?= Security::e($subStatus) ?></span>
        </div>
        <div class="text-2xl font-bold text-slate-900 dark:text-white"><?= Security::e((string) $plan['name']) ?></div>
        <p class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-400"><?= Security::e((string) ($plan['tagline'] ?? Brand::TAGLINE)) ?></p>
        <div class="text-xs text-slate-500 dark:text-slate-400">
            Perpanjangan / berakhir: <strong><?= Security::e($renewalDate) ?> UTC</strong>
            <?php if ($graceUntil): ?>
                <br>Grace billing s/d: <strong><?= Security::e((string) $graceUntil) ?> UTC</strong>
            <?php endif; ?>
        </div>
    </div>

    <div class="from-card p-5 space-y-2">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-slate-500 dark:text-slate-400">Kuota Pageview Bulan Ini (Anti-Boncos)</span>
            <span class="from-badge <?= $quotaStatus === 'ok' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' ?>"><?= Security::e($quotaStatus) ?></span>
        </div>
        <div class="text-2xl font-bold text-slate-900 dark:text-white tabular-nums">
            <?= number_format($usedPv) ?> <span class="text-sm font-normal text-slate-400">/ <?= number_format($quotaLimit) ?></span>
        </div>
        <div class="h-2 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
            <div class="h-full rounded-full <?= $usagePct >= 100 ? 'bg-rose-500' : ($usagePct >= 80 ? 'bg-amber-500' : 'bg-emerald-500') ?>" style="width:<?= min(100, $usagePct) ?>%"></div>
        </div>
        <div class="text-[11px] text-slate-400"><?= $usagePct ?>% terpakai &middot; Grace period 3 hari saat 100%</div>
    </div>

    <div class="from-card p-5 space-y-2">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400">Pemakaian Slot Domain</div>
        <div class="text-2xl font-bold text-slate-900 dark:text-white tabular-nums">
            <?= $activeDomains ?> <span class="text-sm font-normal text-slate-400">/ <?= $maxDomains ?> aktif</span>
        </div>
        <div class="text-xs text-slate-500 dark:text-slate-400">
            Retensi data: <strong><?= (int) $plan['retention_days'] ?> hari</strong> &middot;
            Digest: <strong><?= Security::e((string) ($user['digest_frequency'] ?? 'none')) ?></strong>
        </div>
        <div class="text-[11px] text-slate-400">Domain terkunci: <?= $lockedDomains ?></div>
    </div>
</div>

<!-- Plan Matrix Cards -->
<h2 class="text-base font-bold text-slate-900 dark:text-white mb-3">Pilihan Paket Langganan</h2>
<div class="grid gap-5 lg:grid-cols-3 mb-8">
    <?php foreach ($allPlans as $code => $p): ?>
        <?php $isCurrent = ($code === $currentPlanCode); ?>
        <div class="from-card p-6 flex flex-col justify-between <?= $code === 'premium' ? 'ring-2 ring-emerald-500/80 dark:ring-emerald-400' : '' ?>">
            <div>
                <div class="flex items-center justify-between">
                    <h3 class="text-lg font-bold text-slate-900 dark:text-white"><?= Security::e((string) $p['name']) ?></h3>
                    <?php if ($isCurrent): ?>
                        <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300">Paket Aktif</span>
                    <?php elseif ($code === 'premium'): ?>
                        <span class="from-badge bg-emerald-600 text-white dark:bg-emerald-400 dark:text-slate-950">Lengkap</span>
                    <?php endif; ?>
                </div>
                <div class="mt-3">
                    <span class="text-3xl font-extrabold text-slate-900 dark:text-white"><?= Security::e($idr((int) $p['price_idr'])) ?></span>
                    <span class="text-xs text-slate-400">/bulan</span>
                </div>
                <ul class="mt-5 space-y-2 text-xs text-slate-600 dark:text-slate-300">
                    <li>&check; <strong><?= (int) $p['max_domains'] ?> domain</strong> aktif</li>
                    <li>&check; <strong><?= number_format((int) $p['monthly_pageviews']) ?> pageview</strong>/bulan (+3 hari grace)</li>
                    <li>&check; Retensi data <strong><?= (int) $p['retention_days'] ?> hari</strong></li>
                    <li>&check; Real-time 5 menit &amp; metrik inti</li>
                    <?php if ($code === 'free'): ?>
                        <li>&check; Audit SEO/Security manual 1x/hari</li>
                        <li class="text-slate-400">&times; Tanpa export, share link &amp; custom event</li>
                    <?php elseif ($code === 'starter'): ?>
                        <li>&check; Referrer, OS, Browser, UTM &amp; Export CSV</li>
                        <li>&check; 1 Share Link read-only (watermark)</li>
                        <li>&check; Digest mingguan + Uptime &amp; email alert</li>
                    <?php else: ?>
                        <li>&check; Lokasi Kota + Custom Events + Export CSV &amp; .xlsx</li>
                        <li>&check; Read-Only API Key + Multi-User Tim + Custom CNAME</li>
                        <li>&check; Audit rutin + Peringatan SSL expiry + Webhook alert</li>
                    <?php endif; ?>
                </ul>
            </div>
            <div class="mt-6">
                <?php if ($isCurrent): ?>
                    <button type="button" disabled class="w-full rounded-lg border border-slate-200 py-2 text-xs font-semibold text-slate-400 dark:border-slate-800">Sedang Digunakan</button>
                <?php else: ?>
                    <button type="button" class="change-plan-btn w-full <?= $code === 'free' ? 'from-btn-secondary' : 'from-btn-primary' ?> text-xs"
                            data-plan="<?= Security::e($code) ?>"
                            data-csrf="<?= Security::e($csrfToken) ?>">
                        <?= $code === 'free' ? 'Downgrade ke Free' : 'Pilih Paket ' . Security::e((string) $p['name']) ?>
                    </button>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- Manual Payment Verification & Payment Logs -->
<div class="grid gap-5 lg:grid-cols-3">
    <div class="from-card p-5 space-y-4">
        <h3 class="text-sm font-bold text-slate-900 dark:text-white">Konfirmasi Pembayaran Manual</h3>
        <?php
        $paymentEnabled = (string) ($paymentSettings['payment.enabled'] ?? '1') === '1';
        $bankName = (string) ($paymentSettings['payment.bank_name'] ?? '');
        $bankNumber = (string) ($paymentSettings['payment.bank_account_number'] ?? '');
        $bankHolder = (string) ($paymentSettings['payment.bank_account_name'] ?? '');
        $qrisUrl = (string) ($paymentSettings['payment.qris_image_url'] ?? '');
        $instructions = (string) ($paymentSettings['payment.instructions'] ?? '');
        ?>
        <?php if (!$paymentEnabled): ?>
            <div class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
                Pembayaran manual sedang dinonaktifkan operator. Hubungi
                <?= Security::e((string) ($paymentSettings['branding.support_email'] ?? 'dukungan')) ?> untuk upgrade paket.
            </div>
        <?php else: ?>
            <div class="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600 dark:bg-slate-800/60 dark:text-slate-300 space-y-1">
                <?php if ($bankNumber !== ''): ?>
                    <div>
                        <span class="font-semibold"><?= Security::e($bankName !== '' ? $bankName : 'Transfer bank') ?>:</span>
                        <span class="font-mono"><?= Security::e($bankNumber) ?></span>
                        <?php if ($bankHolder !== ''): ?><span class="text-slate-400">a.n. <?= Security::e($bankHolder) ?></span><?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ($qrisUrl !== ''): ?>
                    <div>QRIS: <a href="<?= Security::e($qrisUrl) ?>" target="_blank" rel="noopener" class="text-emerald-600 underline dark:text-emerald-400">buka gambar QRIS</a></div>
                <?php endif; ?>
                <?php if ($instructions !== ''): ?>
                    <div class="whitespace-pre-line"><?= Security::e($instructions) ?></div>
                <?php endif; ?>
                <?php if ($bankNumber === '' && $qrisUrl === '' && $instructions === ''): ?>
                    <div>Operator belum mengisi detail rekening. Hubungi dukungan sebelum mentransfer.</div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            Catat bukti transfer manual (bank / QRIS). Admin dapat memverifikasi untuk mengaktifkan paket secara instan.
        </p>
        <form id="manualPaymentForm" class="space-y-3 text-xs">
            <div>
                <label class="block font-medium mb-1">Paket Tujuan</label>
                <select name="plan_code" class="from-input py-1.5 text-xs">
                    <option value="starter">Starter — Rp 25.000/bln</option>
                    <option value="premium">Premium — Rp 100.000/bln</option>
                </select>
            </div>
            <div>
                <label class="block font-medium mb-1">Metode Pembayaran</label>
                <select name="payment_method" class="from-input py-1.5 text-xs">
                    <option value="manual_bca">Transfer Bank BCA</option>
                    <option value="manual_mandiri">Transfer Bank Mandiri</option>
                    <option value="qris">QRIS</option>
                </select>
            </div>
            <div>
                <label class="block font-medium mb-1">Catatan / Referensi Pengirim</label>
                <input type="text" name="notes" placeholder="Contoh: a.n. Budi Santoso" class="from-input py-1.5 text-xs">
            </div>
            <button type="submit" class="from-btn-primary text-xs w-full" <?= $paymentEnabled ? '' : 'disabled' ?>>Kirim Konfirmasi Pembayaran</button>
        </form>
    </div>

    <div class="from-card p-5 lg:col-span-2">
        <h3 class="text-sm font-bold text-slate-900 dark:text-white mb-4">Riwayat Pembayaran (<code>payment_logs</code>)</h3>
        <?php if ($payments === []): ?>
            <div class="py-8 text-center text-xs text-slate-400">Belum ada catatan pembayaran manual maupun webhook.</div>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead>
                        <tr class="border-b border-slate-200 text-slate-500 dark:border-slate-800">
                            <th class="py-2 pr-3">Referensi</th>
                            <th class="py-2 pr-3">Paket</th>
                            <th class="py-2 pr-3">Nominal</th>
                            <th class="py-2 pr-3">Status</th>
                            <th class="py-2">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
                        <?php foreach ($payments as $pay): ?>
                            <tr>
                                <td class="py-2.5 pr-3 font-mono text-[11px] text-slate-700 dark:text-slate-300"><?= Security::e((string) $pay['reference_id']) ?></td>
                                <td class="py-2.5 pr-3 capitalize font-medium"><?= Security::e((string) $pay['plan_code']) ?></td>
                                <td class="py-2.5 pr-3 tabular-nums"><?= Security::e($idr((int) $pay['amount'])) ?></td>
                                <td class="py-2.5 pr-3">
                                    <span class="from-badge <?= $pay['status'] === 'paid' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' ?>">
                                        <?= Security::e((string) $pay['status']) ?>
                                    </span>
                                </td>
                                <td class="py-2.5">
                                    <?php if ($pay['status'] === 'pending'): ?>
                                        <button type="button" class="verify-pay-btn text-emerald-600 hover:underline font-semibold dark:text-emerald-400"
                                                data-payment-id="<?= (int) $pay['id'] ?>"
                                                data-csrf="<?= Security::e($csrfToken) ?>">
                                            Verifikasi (Admin)
                                        </button>
                                    <?php else: ?>
                                        <span class="text-slate-400 text-[11px]"><?= Security::e((string) ($pay['verified_at'] ?? '-')) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var CSRF = <?= json_encode($csrfToken) ?>;

    function postBilling(payload) {
        payload._csrf = CSRF;
        return fetch('/api/billing.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
            body: JSON.stringify(payload)
        }).then(function (r) { return r.json(); });
    }

    document.querySelectorAll('.change-plan-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var planCode = btn.getAttribute('data-plan');
            btn.disabled = true;
            postBilling({ action: 'change_plan', plan_code: planCode, status: 'active' }).then(function (j) {
                if (j.ok) {
                    var locked = j.result && j.result.locked_domains ? j.result.locked_domains : 0;
                    if (locked > 0) {
                        if (window.FromApp) window.FromApp.toast('Paket diubah ke ' + planCode + '. ' + locked + ' domain berlebih dikunci — silakan pilih domain aktif.', 'info');
                    } else {
                        if (window.FromApp) window.FromApp.toast('Paket berhasil diubah ke ' + planCode + '.', 'success');
                    }
                    setTimeout(function () { window.location.reload(); }, 600);
                } else {
                    if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || 'Gagal mengubah paket.', 'error');
                    btn.disabled = false;
                }
            });
        });
    });

    var dgForm = document.getElementById('downgradeSelectForm');
    if (dgForm) {
        dgForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var ids = [];
            dgForm.querySelectorAll('input[name="keep_site_ids"]:checked').forEach(function (cb) {
                ids.push(parseInt(cb.value, 10));
            });
            postBilling({ action: 'downgrade_select', keep_site_ids: ids }).then(function (j) {
                if (j.ok) {
                    if (window.FromApp) window.FromApp.toast('Pilihan domain aktif berhasil disimpan.', 'success');
                    setTimeout(function () { window.location.reload(); }, 500);
                } else {
                    if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || 'Gagal menyimpan pilihan domain.', 'error');
                }
            });
        });
    }

    var mpForm = document.getElementById('manualPaymentForm');
    if (mpForm) {
        mpForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var fd = new FormData(mpForm);
            postBilling({
                action: 'submit_manual_payment',
                plan_code: fd.get('plan_code'),
                payment_method: fd.get('payment_method'),
                notes: fd.get('notes')
            }).then(function (j) {
                if (j.ok) {
                    if (window.FromApp) window.FromApp.toast('Konfirmasi pembayaran dikirim.', 'success');
                    setTimeout(function () { window.location.reload(); }, 500);
                } else {
                    if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || 'Gagal mengirim pembayaran.', 'error');
                }
            });
        });
    }

    document.querySelectorAll('.verify-pay-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var pid = parseInt(btn.getAttribute('data-payment-id'), 10);
            postBilling({ action: 'verify_payment', payment_id: pid }).then(function (j) {
                if (j.ok) {
                    if (window.FromApp) window.FromApp.toast('Pembayaran terverifikasi & paket diaktifkan!', 'success');
                    setTimeout(function () { window.location.reload(); }, 500);
                } else {
                    if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || 'Gagal memverifikasi.', 'error');
                }
            });
        });
    });
})();
</script>

<?php
/** @var list<array<string, mixed>> $payments */
/** @var array<string, mixed> $proration */
$payments = $payments ?? [];
$proration = $proration ?? [];
$currency = (string) (($paymentSettings['currency'] ?? null) ?: 'IDR');
$fmt = static fn(float $n): string => number_format($n, 0, ',', '.');
?>
<section class="mt-4 grid grid-cols-1 gap-3 lg:grid-cols-3">
    <div class="from-card p-4 lg:col-span-2">
        <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Riwayat pembayaran &amp; invoice</h2>
        <p class="mt-0.5 text-[10px] text-slate-400">Unduh faktur PDF per transaksi</p>
        <div class="mt-2 overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="text-[10px] uppercase tracking-wider text-slate-400">
                    <tr>
                        <th class="py-1.5 pr-3">Tanggal</th>
                        <th class="py-1.5 pr-3">Paket</th>
                        <th class="py-1.5 pr-3">Nominal</th>
                        <th class="py-1.5 pr-3">Status</th>
                        <th class="py-1.5 pr-3">Invoice</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php if ($payments === []): ?>
                        <tr><td colspan="5" class="py-3 text-center text-slate-400">Belum ada pembayaran tercatat.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($payments as $payment): ?>
                        <tr>
                            <td class="py-1.5 pr-3 text-slate-500 dark:text-slate-400"><?= Security::e(substr((string) $payment['created_at'], 0, 10)) ?></td>
                            <td class="py-1.5 pr-3"><?= Security::e(ucfirst((string) $payment['plan_code'])) ?></td>
                            <td class="py-1.5 pr-3 tabular-nums"><?= $currency ?> <?= $fmt((float) $payment['amount']) ?></td>
                            <td class="py-1.5 pr-3">
                                <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold <?= $payment['status'] === 'paid' ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300' ?>">
                                    <?= Security::e((string) $payment['status']) ?>
                                </span>
                            </td>
                            <td class="py-1.5 pr-3">
                                <a href="/app/billing/invoice?id=<?= (int) $payment['id'] ?>" class="text-emerald-600 hover:underline dark:text-emerald-400">PDF</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="from-card p-4">
        <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">Prorata upgrade</h2>
        <p class="mt-0.5 text-[10px] text-slate-400">Perkiraan bila naik ke Premium sekarang</p>
        <dl class="mt-2 space-y-1.5 text-xs">
            <div class="flex justify-between"><dt class="text-slate-500 dark:text-slate-400">Sisa hari</dt><dd class="tabular-nums"><?= (int) ($proration['days_remaining'] ?? 0) ?> hari</dd></div>
            <div class="flex justify-between"><dt class="text-slate-500 dark:text-slate-400">Kredit paket kini</dt><dd class="tabular-nums"><?= $currency ?> <?= $fmt((float) ($proration['credit'] ?? 0)) ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-500 dark:text-slate-400">Biaya paket baru</dt><dd class="tabular-nums"><?= $currency ?> <?= $fmt((float) ($proration['charge'] ?? 0)) ?></dd></div>
            <div class="flex justify-between border-t border-slate-100 pt-1.5 text-sm font-semibold dark:border-slate-800"><dt>Harus dibayar</dt><dd class="tabular-nums"><?= $currency ?> <?= $fmt((float) ($proration['due'] ?? 0)) ?></dd></div>
        </dl>
        <p class="mt-2 text-[10px] text-slate-400">
            <?= !empty($gatewayAutomatic) ? 'Gateway otomatis aktif — tautan pembayaran dibuat saat checkout.' : 'Mode pembayaran manual: verifikasi transfer oleh admin.' ?>
        </p>
    </div>
</section>
