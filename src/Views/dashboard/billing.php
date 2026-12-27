<?php

declare(strict_types=1);

use From\Core\Config;
use From\Core\Database;
use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;

/** @var array<string, mixed> $user */
/** @var list<array<string, mixed>> $sites */
/** @var array<string, mixed> $plan */
/** @var array<string, mixed> $subscription */
/** @var array<string, mixed> $usage */
/** @var array<string, string> $paymentSettings */

$ownerId = (int) ($user['tenant_owner_id'] ?? $user['id']);
$csrfToken = Security::csrfToken();
$allPlans = \From\Services\SubscriptionService::publicPlans();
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

/** @var bool $selfServiceUpgrade */
/** @var bool $trialAvailable */
/** @var int $trialDays */
/** @var string|null $trialUsedAt */
$selfServiceUpgrade = (bool) ($selfServiceUpgrade ?? false);
$trialAvailable = (bool) ($trialAvailable ?? false);
$trialDays = (int) ($trialDays ?? 14);
$trialUsedAt = $trialUsedAt ?? null;
$currentRank = \From\Services\SubscriptionService::planRank($currentPlanCode);

// Pembayaran yang masih menunggu verifikasi, per paket (badge di kartu paket).
$pendingByPlan = [];
foreach ($payments as $payRow) {
    if ((string) $payRow['status'] === 'pending' && !isset($pendingByPlan[(string) $payRow['plan_code']])) {
        $pendingByPlan[(string) $payRow['plan_code']] = $payRow;
    }
}

$idr = static fn(int $n): string => $n === 0 ? 'Rp 0' : 'Rp ' . number_format($n, 0, ',', '.');

// Superadmin memakai paket internal "unlimited": tidak ada tagihan bulanan, invoice,
// pembayaran, uji coba, atau batas resource — jadi seluruh UI billing tenant tidak
// relevan dan diganti ringkasan berikut.
$isUnlimitedPlan = \From\Services\SubscriptionService::isUnlimitedPlan($plan);
?>
<?php if ($isUnlimitedPlan): ?>
    <div class="mb-5">
        <h1 class="text-lg font-bold text-slate-900 dark:text-white"><?= t('Billing') ?></h1>
        <p class="text-[11px] text-slate-500 dark:text-slate-400"><?= t('Superadmin access — no monthly billing, no resource limits.') ?></p>
    </div>

    <div class="from-card mb-5 space-y-2 p-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Current plan') ?></span>
            <span class="from-badge bg-indigo-100 text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-300 uppercase">superadmin</span>
        </div>
        <div class="text-2xl font-bold text-slate-900 dark:text-white"><?= Security::e((string) $plan['name']) ?></div>
        <p class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-400"><?= Security::e((string) ($plan['tagline'] ?? '')) ?></p>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            <?= t('This account is never billed: no invoice, no payment reminder, no plan expiry. Every limit is lifted.') ?>
        </p>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <?php
        $unlimitedFacts = [
            [t('Active domains'), number_format((int) $plan['max_domains'])],
            [t('Pageviews per month'), number_format((int) $plan['monthly_pageviews'])],
            [t('Data retention'), (int) $plan['retention_days'] . ' ' . t('days')],
            [t('Raw data retention'), (int) $plan['raw_retention_days'] . ' ' . t('days')],
        ];
        foreach ($unlimitedFacts as $fact): ?>
            <div class="from-card px-4 py-3">
                <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500"><?= Security::e($fact[0]) ?></div>
                <div class="mt-0.5 text-base font-bold tabular-nums text-slate-900 dark:text-white"><?= Security::e($fact[1]) ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="from-card mt-5 p-5">
        <h2 class="text-sm font-bold text-slate-900 dark:text-white"><?= t('Included without limits') ?></h2>
        <div class="mt-2 grid gap-1.5 text-xs text-slate-600 dark:text-slate-300 sm:grid-cols-2 lg:grid-cols-3">
            <?php
            $included = [
                t('CSV & .xlsx export'),
                t('Read-only API keys'),
                t('Team members'),
                t('Read-only share links'),
                t('Webhook alerts + SSL expiry warnings'),
                t('City data + custom events'),
                t('Scheduled SEO & security audits'),
                t('Hourly uptime checks'),
                t('Retention beyond Premium'),
            ];
            foreach ($included as $item): ?>
                <div>&check; <?= Security::e($item) ?></div>
            <?php endforeach; ?>
        </div>
        <p class="mt-3 text-[11px] text-slate-400 dark:text-slate-500">
            <?= t('Superadmin plans are managed in the admin console; this account never receives a monthly invoice.') ?>
        </p>
    </div>
    <?php return; ?>
<?php endif; ?>

<!-- Grace Period / Paused Status Banner -->
<?php if ($quotaStatus === 'grace' || $quotaStatus === 'paused'): ?>
    <div class="mb-6 rounded-xl border <?= $quotaStatus === 'paused' ? 'border-rose-300 bg-rose-50 text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200' : 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200' ?> p-4 text-sm">
        <div class="font-semibold">
            <?= $quotaStatus === 'paused' ? t('Ingestion paused (429 quota exceeded)') : t('Grace period active at 100% quota') ?>
        </div>
        <p class="mt-1 text-xs">
            <?php if ($quotaStatus === 'grace'): ?>
                <?= t('The monthly quota reached 100%. Ingestion stays active until') ?> <strong><?= Security::e((string) $graceEndsAt) ?> UTC</strong>. <?= t('Upgrade to raise the quota instantly.') ?>
            <?php else: ?>
                <?= t('The grace period ended. Ingestion is paused until you upgrade to Starter/Premium or a new billing cycle starts.') ?>
            <?php endif; ?>
        </p>
    </div>
<?php endif; ?>

<!-- Interactive Downgrade Domain Selection Panel (Invariant #6) -->
<?php if ($pendingSelection || $lockedDomains > 0): ?>
    <div id="downgradePanel" class="mb-6 from-card border-amber-300 bg-amber-50/50 p-5 dark:border-amber-800/70 dark:bg-amber-950/20 space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <div>
                <h2 class="text-base font-bold text-amber-900 dark:text-amber-200"><?= t('Choose active domains & archive the rest (downgrade rule)') ?></h2>
                <p class="text-xs text-amber-800/90 dark:text-amber-300/90 mt-0.5">
                    <?= t('Your active plan') ?> (<strong><?= Security::e((string) $plan['name']) ?></strong>) <?= t('allows at most') ?> <strong><?= $maxDomains ?> <?= t('active domains') ?></strong>.
                    <?= t('The oldest domains stay active deterministically and any excess is temporarily locked. You can keep up to') ?> <strong><?= $maxDomains ?> <?= t('domains') ?></strong> <?= t('active below.') ?>
                </p>
            </div>
            <span class="from-badge bg-amber-200 text-amber-900 dark:bg-amber-900 dark:text-amber-200 shrink-0">
                <?= t('Active:') ?> <?= $activeDomains ?> / <?= $maxDomains ?> &middot; <?= t('Locked:') ?> <?= $lockedDomains ?>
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
                                    <span class="text-emerald-600 dark:text-emerald-400 font-medium"><?= t('Receiving tracking') ?></span>
                                <?php else: ?>
                                    <span class="text-amber-600 dark:text-amber-400 font-medium"><?= Security::e((string) ($s['archive_reason'] ?? t('Locked / archived'))) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="flex items-center gap-3">
                <button type="submit" class="from-btn-primary text-xs"><?= t('Save active domain selection') ?></button>
                <a href="/app/sites" class="from-btn-ghost text-xs"><?= t('Manage all domains') ?></a>
            </div>
        </form>
    </div>
<?php endif; ?>

<!-- Current Subscription & Monthly Quota Summary -->
<div class="grid gap-5 lg:grid-cols-3 mb-6">
    <div class="from-card p-5 space-y-2">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Current plan') ?></span>
            <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300 uppercase"><?= Security::e($subStatus) ?></span>
        </div>
        <div class="text-2xl font-bold text-slate-900 dark:text-white"><?= Security::e((string) $plan['name']) ?></div>
        <p class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-400"><?= Security::e((string) ($plan['tagline'] ?? Brand::TAGLINE)) ?></p>
        <div class="text-xs text-slate-500 dark:text-slate-400">
            <?= t('Renewal / expires:') ?> <strong><?= Security::e($renewalDate) ?> UTC</strong>
            <?php if ($graceUntil): ?>
                <br><?= t('Billing grace until:') ?> <strong><?= Security::e((string) $graceUntil) ?> UTC</strong>
            <?php endif; ?>
        </div>
    </div>

    <div class="from-card p-5 space-y-2">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Pageview quota this month') ?></span>
            <span class="from-badge <?= $quotaStatus === 'ok' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' ?>"><?= Security::e($quotaStatus) ?></span>
        </div>
        <div class="text-2xl font-bold text-slate-900 dark:text-white tabular-nums">
            <?= number_format($usedPv) ?> <span class="text-sm font-normal text-slate-400">/ <?= number_format($quotaLimit) ?></span>
        </div>
        <div class="h-2 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
            <div class="h-full rounded-full <?= $usagePct >= 100 ? 'bg-rose-500' : ($usagePct >= 80 ? 'bg-amber-500' : 'bg-emerald-500') ?>" style="width:<?= min(100, $usagePct) ?>%"></div>
        </div>
        <div class="text-[11px] text-slate-400"><?= $usagePct ?>% <?= t('used') ?> &middot; <?= t('3-day grace period at 100%') ?></div>
    </div>

    <div class="from-card p-5 space-y-2">
        <div class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Domain slot usage') ?></div>
        <div class="text-2xl font-bold text-slate-900 dark:text-white tabular-nums">
            <?= $activeDomains ?> <span class="text-sm font-normal text-slate-400">/ <?= $maxDomains ?> <?= t('active') ?></span>
        </div>
        <div class="text-xs text-slate-500 dark:text-slate-400">
            <?= t('Data retention:') ?> <strong><?= (int) $plan['retention_days'] ?> <?= t('days') ?></strong> &middot;
            Digest: <strong><?= Security::e((string) ($user['digest_frequency'] ?? 'none')) ?></strong>
        </div>
        <div class="text-[11px] text-slate-400"><?= t('Locked domains:') ?> <?= $lockedDomains ?></div>
    </div>
</div>

<!-- Plan Matrix Cards -->
<h2 class="text-base font-bold text-slate-900 dark:text-white mb-3"><?= t('Subscription plans') ?></h2>
<?php if (!$selfServiceUpgrade): ?>
    <div class="mb-4 rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-xs text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/30 dark:text-emerald-200">
        <div class="font-semibold"><?= t('How plan activation works') ?></div>
        <ul class="mt-1.5 list-disc pl-4 space-y-0.5">
            <li><?= t('Downgrades (including back to Free) take effect immediately.') ?></li>
            <li><?= t('Paid plans activate only after a payment is verified by an admin or confirmed by the gateway webhook.') ?></li>
            <?php if ($trialAvailable): ?>
                <li><?= t('You can still start one free trial of :days days for any paid plan.', ['days' => $trialDays]) ?></li>
            <?php elseif ($trialUsedAt !== null): ?>
                <li><?= t('The one-time free trial was already used on :date — paid activation requires a verified payment.', ['date' => substr((string) $trialUsedAt, 0, 10)]) ?></li>
            <?php endif; ?>
        </ul>
    </div>
<?php else: ?>
    <div class="mb-4 rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200">
        <div class="font-semibold"><?= t('Self-service plan switch is enabled') ?></div>
        <p class="mt-1"><?= t('billing.self_service_upgrade is on, so tenants can activate paid plans without a payment. Turn it off in the admin configuration for production billing.') ?></p>
    </div>
<?php endif; ?>
<div class="grid gap-5 lg:grid-cols-3 mb-8">
    <?php foreach ($allPlans as $code => $p): ?>
        <?php $isCurrent = ($code === $currentPlanCode); ?>
        <div class="from-card p-6 flex flex-col justify-between <?= $code === 'premium' ? 'ring-2 ring-emerald-500/80 dark:ring-emerald-400' : '' ?>">
            <div>
                <div class="flex items-center justify-between">
                    <h3 class="text-lg font-bold text-slate-900 dark:text-white"><?= Security::e((string) $p['name']) ?></h3>
                    <?php if ($isCurrent): ?>
                        <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300"><?= t('Active plan') ?></span>
                    <?php elseif ($code === 'premium'): ?>
                        <span class="from-badge bg-emerald-600 text-white dark:bg-emerald-400 dark:text-slate-950">Lengkap</span>
                    <?php endif; ?>
                </div>
                <div class="mt-3">
                    <span class="text-3xl font-extrabold text-slate-900 dark:text-white"><?= Security::e($idr((int) $p['price_idr'])) ?></span>
                    <span class="text-xs text-slate-400">/<?= t('mo') ?></span>
                </div>
                <ul class="mt-5 space-y-2 text-xs text-slate-600 dark:text-slate-300">
                    <li>&check; <strong><?= (int) $p['max_domains'] ?> domain</strong> aktif</li>
                    <li>&check; <strong><?= number_format((int) $p['monthly_pageviews']) ?> pageview</strong>/<?= t('mo') ?> (+3 <?= t('days') ?> <?= t('grace') ?>)</li>
                    <li>&check; <?= t('Data retention') ?> <strong><?= (int) $p['retention_days'] ?> <?= t('days') ?></strong></li>
                    <li>&check; <?= t('5-minute real-time & core metrics') ?></li>
                    <?php if ($code === 'free'): ?>
                        <li>&check; <?= t('Manual SEO/security audits once a day') ?></li>
                        <li class="text-slate-400">&times; <?= t('No export, share link & custom events') ?></li>
                    <?php elseif ($code === 'starter'): ?>
                        <li>&check; <?= t('Referrer, OS, browser, UTM & CSV export') ?></li>
                        <li>&check; <?= t('1 read-only share link (watermark)') ?></li>
                        <li>&check; <?= t('Weekly digest + uptime & email alerts') ?></li>
                    <?php else: ?>
                        <li>&check; <?= t('City data + custom events + CSV & .xlsx export') ?></li>
                        <li>&check; <?= t('Read-only API key + team members + custom CNAME') ?></li>
                        <li>&check; <?= t('Scheduled audits + SSL expiry warnings + webhook alerts') ?></li>
                    <?php endif; ?>
                </ul>
            </div>
            <div class="mt-6 space-y-2">
                <?php $pending = $pendingByPlan[$code] ?? null; ?>
                <?php if ($pending !== null && !$isCurrent): ?>
                    <div class="rounded-lg bg-amber-50 px-3 py-2 text-[11px] text-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                        <?= t('Awaiting verification:') ?>
                        <span class="font-mono"><?= Security::e((string) $pending['reference_id']) ?></span>
                        &middot; <?= Security::e($idr((int) $pending['amount'])) ?>
                    </div>
                <?php endif; ?>
                <?php if ($isCurrent): ?>
                    <button type="button" disabled class="w-full rounded-lg border border-slate-200 py-2 text-xs font-semibold text-slate-400 dark:border-slate-800"><?= t('Currently in use') ?></button>
                <?php elseif ($code === 'free' || \From\Services\SubscriptionService::planRank($code) < $currentRank): ?>
                    <button type="button" class="change-plan-btn w-full from-btn-secondary text-xs"
                            data-plan="<?= Security::e($code) ?>"
                            data-mode="downgrade"
                            data-csrf="<?= Security::e($csrfToken) ?>">
                        <?= $code === 'free' ? t('Downgrade to Free') : t('Switch to :plan', ['plan' => (string) $p['name']]) ?>
                    </button>
                    <p class="text-center text-[10px] text-slate-400"><?= t('Takes effect immediately.') ?></p>
                <?php elseif ($selfServiceUpgrade): ?>
                    <button type="button" class="change-plan-btn w-full from-btn-primary text-xs"
                            data-plan="<?= Security::e($code) ?>"
                            data-mode="activate"
                            data-csrf="<?= Security::e($csrfToken) ?>">
                        <?= t('Activate :plan now', ['plan' => (string) $p['name']]) ?>
                    </button>
                <?php else: ?>
                    <?php if ($trialAvailable): ?>
                        <button type="button" class="trial-plan-btn w-full from-btn-secondary text-xs"
                                data-plan="<?= Security::e($code) ?>"
                                data-csrf="<?= Security::e($csrfToken) ?>">
                            <?= t('Start :days-day free trial', ['days' => $trialDays]) ?>
                        </button>
                    <?php endif; ?>
                    <button type="button" class="request-plan-btn w-full from-btn-primary text-xs"
                            data-plan="<?= Security::e($code) ?>"
                            data-plan-name="<?= Security::e((string) $p['name']) ?>"
                            data-amount="<?= Security::e($idr((int) $p['price_idr'])) ?>" <?= $paymentEnabled ? '' : 'disabled' ?>>
                        <?= t('Request :plan upgrade', ['plan' => (string) $p['name']]) ?>
                    </button>
                    <p class="text-center text-[10px] text-slate-400">
                        <?= $paymentEnabled ? t('Active after the payment is verified.') : t('Payment is disabled by the operator.') ?>
                    </p>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- Manual Payment Verification & Payment Logs -->
<div class="grid gap-5 lg:grid-cols-3">
    <div class="from-card p-5 space-y-4">
        <h3 class="text-sm font-bold text-slate-900 dark:text-white"><?= t('Manual payment confirmation') ?></h3>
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
                        <?php if ($bankHolder !== ''): ?><span class="text-slate-400"><?= t('a/n') ?> <?= Security::e($bankHolder) ?></span><?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ($qrisUrl !== ''): ?>
                    <div>QRIS: <a href="<?= Security::e($qrisUrl) ?>" target="_blank" rel="noopener" class="text-emerald-600 underline dark:text-emerald-400"><?= t('open QRIS image') ?></a></div>
                <?php endif; ?>
                <?php if ($instructions !== ''): ?>
                    <div class="whitespace-pre-line"><?= Security::e($instructions) ?></div>
                <?php endif; ?>
                <?php if ($bankNumber === '' && $qrisUrl === '' && $instructions === ''): ?>
                    <div><?= t('The operator has not filled in bank details yet. Contact support before transferring.') ?></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            <?= t('Record manual transfer proof (bank / QRIS). An admin verifies it to activate the plan instantly.') ?>
        </p>
        <form id="manualPaymentForm" class="space-y-3 text-xs">
            <div>
                <label class="block font-medium mb-1"><?= t('Target plan') ?></label>
                <select name="plan_code" class="from-input py-1.5 text-xs">
                    <option value="starter">Starter — Rp 25,000/<?= t('mo') ?></option>
                    <option value="premium">Premium — Rp 100,000/<?= t('mo') ?></option>
                </select>
            </div>
            <div>
                <label class="block font-medium mb-1"><?= t('Payment method') ?></label>
                <select name="payment_method" class="from-input py-1.5 text-xs">
                    <option value="manual_bca"><?= t('BCA bank transfer') ?></option>
                    <option value="manual_mandiri"><?= t('Mandiri bank transfer') ?></option>
                    <option value="qris">QRIS</option>
                </select>
            </div>
            <div>
                <label class="block font-medium mb-1"><?= t('Note / sender reference') ?></label>
                <input type="text" name="notes" placeholder="Contoh: a.n. Budi Santoso" class="from-input py-1.5 text-xs">
            </div>
            <button type="submit" class="from-btn-primary text-xs w-full" <?= $paymentEnabled ? '' : 'disabled' ?>><?= t('Send payment confirmation') ?></button>
        </form>
    </div>

    <div class="from-card p-5 lg:col-span-2">
        <h3 class="text-sm font-bold text-slate-900 dark:text-white mb-4"><?= t('Payment history') ?> (<code>payment_logs</code>)</h3>
        <?php if ($payments === []): ?>
            <div class="py-8 text-center text-xs text-slate-400"><?= t('No manual or webhook payments recorded yet.') ?></div>
        <?php else: ?>
            <div class="overflow-x-auto">
                <div class="-mx-1 overflow-x-auto pb-1">
                    <table class="w-full min-w-[26rem] text-left text-xs">
                    <thead>
                        <tr class="border-b border-slate-200 text-slate-500 dark:border-slate-800">
                            <th class="py-2 pr-3"><?= t('Reference') ?></th>
                            <th class="py-2 pr-3"><?= t('Plan') ?></th>
                            <th class="py-2 pr-3"><?= t('Amount') ?></th>
                            <th class="py-2 pr-3">Status</th>
                            <th class="py-2"><?= t('Action') ?></th>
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
                                        <span class="text-[11px] font-medium text-amber-600 dark:text-amber-400"><?= t('Waiting for admin verification') ?></span>
                                    <?php else: ?>
                                        <span class="text-slate-400 text-[11px]"><?= Security::e((string) ($pay['verified_at'] ?? '-')) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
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

    function toast(message, type) {
        if (window.FromApp) window.FromApp.toast(message, type);
    }

    // Arahkan ke formulir konfirmasi pembayaran dengan paket sudah terpilih.
    function focusManualPayment(planCode, message) {
        var form = document.getElementById('manualPaymentForm');
        var select = form ? form.querySelector('select[name="plan_code"]') : null;
        if (select && planCode) {
            select.value = planCode;
        }
        if (form) {
            form.scrollIntoView({ behavior: 'smooth', block: 'center' });
            if (select) select.focus({ preventScroll: true });
        }
        if (message) toast(message, 'info');
    }

    function submitPlanChange(btn, payload, successMessage) {
        btn.disabled = true;
        postBilling(payload).then(function (j) {
            if (j.ok) {
                var result = j.result || {};
                var locked = result.locked_domains ? result.locked_domains : 0;
                var msg = successMessage || (result.mode === 'downgrade' ? t('The plan was switched.') : t('The plan is active.'));
                if (locked > 0) {
                    msg += ' ' + t('Excess domains were locked — choose the active ones below.');
                }
                toast(msg, 'success');
                setTimeout(function () { window.location.reload(); }, 700);
                return;
            }
            var err = j.error || {};
            if (err.code === 'PAYMENT_REQUIRED') {
                var details = err.details || {};
                focusManualPayment(details.plan_code, err.message);
            } else {
                toast(err.message || t('Failed to change the plan.'), 'error');
            }
            btn.disabled = false;
        }).catch(function () {
            toast(t('Failed to change the plan.'), 'error');
            btn.disabled = false;
        });
    }

    document.querySelectorAll('.change-plan-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            submitPlanChange(btn, { action: 'change_plan', plan_code: btn.getAttribute('data-plan') });
        });
    });

    document.querySelectorAll('.trial-plan-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            submitPlanChange(
                btn,
                { action: 'change_plan', plan_code: btn.getAttribute('data-plan'), use_trial: true },
                t('The free trial is active. Paid activation needs a verified payment afterwards.')
            );
        });
    });

    document.querySelectorAll('.request-plan-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            focusManualPayment(
                btn.getAttribute('data-plan'),
                t('Fill in the transfer reference for the :plan plan (:amount). The plan activates after the admin verifies it.', {
                    plan: btn.getAttribute('data-plan-name') || btn.getAttribute('data-plan'),
                    amount: btn.getAttribute('data-amount') || ''
                })
            );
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
                    toast(t('Active domain selection saved.'), 'success');
                    setTimeout(function () { window.location.reload(); }, 500);
                } else {
                    if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || t('Failed to save the domain selection.'), 'error');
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
                    toast(t('Payment confirmation sent. An admin will verify it.'), 'success');
                    setTimeout(function () { window.location.reload(); }, 500);
                } else {
                    if (window.FromApp) window.FromApp.toast((j.error && j.error.message) || t('Failed to send the payment.'), 'error');
                }
            });
        });
    }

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
        <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= t('Payment & invoice history') ?></h2>
        <p class="mt-0.5 text-[10px] text-slate-400"><?= t('Download a PDF invoice per transaction') ?></p>
        <div class="mt-2 overflow-x-auto">
            <div class="-mx-1 overflow-x-auto pb-1">
                <table class="w-full min-w-[26rem] text-left text-xs">
                <thead class="text-[10px] uppercase tracking-wider text-slate-400">
                    <tr>
                        <th class="py-1.5 pr-3"><?= t('Date') ?></th>
                        <th class="py-1.5 pr-3"><?= t('Plan') ?></th>
                        <th class="py-1.5 pr-3"><?= t('Amount') ?></th>
                        <th class="py-1.5 pr-3">Status</th>
                        <th class="py-1.5 pr-3">Invoice</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php if ($payments === []): ?>
                        <tr><td colspan="5" class="py-3 text-center text-slate-400"><?= t('No payments recorded yet.') ?></td></tr>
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
    </div>

    <div class="from-card p-4">
        <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= t('Prorated upgrade') ?></h2>
        <p class="mt-0.5 text-[10px] text-slate-400"><?= t('Estimate if you upgrade to Premium now') ?></p>
        <dl class="mt-2 space-y-1.5 text-xs">
            <div class="flex justify-between"><dt class="text-slate-500 dark:text-slate-400"><?= t('Days remaining') ?></dt><dd class="tabular-nums"><?= (int) ($proration['days_remaining'] ?? 0) ?> <?= t('days') ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-500 dark:text-slate-400"><?= t('Current plan credit') ?></dt><dd class="tabular-nums"><?= $currency ?> <?= $fmt((float) ($proration['credit'] ?? 0)) ?></dd></div>
            <div class="flex justify-between"><dt class="text-slate-500 dark:text-slate-400"><?= t('New plan charge') ?></dt><dd class="tabular-nums"><?= $currency ?> <?= $fmt((float) ($proration['charge'] ?? 0)) ?></dd></div>
            <div class="flex justify-between border-t border-slate-100 pt-1.5 text-sm font-semibold dark:border-slate-800"><dt><?= t('Amount due') ?></dt><dd class="tabular-nums"><?= $currency ?> <?= $fmt((float) ($proration['due'] ?? 0)) ?></dd></div>
        </dl>
        <p class="mt-2 text-[10px] text-slate-400">
            <?= !empty($gatewayAutomatic) ? t('Automatic gateway active — a payment link is created at checkout.') : t('Manual payment mode: transfers are verified by an admin.') ?>
        </p>
    </div>
</section>
