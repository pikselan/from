<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array<string, mixed> $user */
/** @var list<array<string, mixed>> $sites */
/** @var array<string, mixed> $plan */
/** @var array<string, mixed> $subscription */
/** @var string $appUrl */
/** @var bool $openNew */

$csrfToken = Security::csrfToken();
$activeDomainsCount = count(array_filter($sites, static fn(array $s): bool => !empty($s['is_active']) && empty($s['is_locked'])));
$maxDomains = (int) $plan['max_domains'];
$canShare = (int) ($plan['max_share_links'] ?? 0) > 0;
$canCustomCname = !empty($plan['custom_cname']);
$selfExcluded = (int) ($user['self_excluded'] ?? 0) === 1;

$tzList = [
    'Asia/Jakarta' => 'Asia/Jakarta (WIB, UTC+7)',
    'Asia/Makassar' => 'Asia/Makassar (WITA, UTC+8)',
    'Asia/Jayapura' => 'Asia/Jayapura (WIT, UTC+9)',
    'Asia/Singapore' => 'Asia/Singapore (UTC+8)',
    'Asia/Tokyo' => 'Asia/Tokyo (UTC+9)',
    'UTC' => 'UTC (GMT+0)',
    'Europe/London' => 'Europe/London',
    'America/New_York' => 'America/New_York',
];
?>
<div class="space-y-6">
    <!-- Header Row -->
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h2 class="text-xl font-bold text-slate-900 dark:text-white"><?= t('Domain & tracking snippet management') ?></h2>
            <p class="text-sm text-slate-500 dark:text-slate-400">
                <?= t('Manage registered domains, paste the lightweight snippet, control read-only share links, and toggle self-exclusion.') ?>
            </p>
        </div>
        <div class="flex items-center gap-2.5">
            <span class="from-badge bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300 tabular-nums">
                <?= $activeDomainsCount ?> / <?= $maxDomains ?> <?= t('active domains') ?>
            </span>
            <button type="button" id="openAddDomainBtn" class="from-btn-primary">+ <?= t('Add domain') ?></button>
        </div>
    </div>

    <!-- Self-Exclusion Banner Card -->
    <div class="from-card p-4 sm:p-5 flex flex-wrap items-center justify-between gap-4 border-emerald-200/70 bg-emerald-50/40 dark:border-emerald-900/50 dark:bg-emerald-950/20">
        <div class="flex items-start gap-3">
            <span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/></svg>
            </span>
            <div>
                <div class="font-semibold text-sm text-slate-900 dark:text-white"><?= t('Self-exclusion (ignore internal visits)') ?></div>
                <p class="text-xs text-slate-600 dark:text-slate-400 mt-0.5">
                    <?= t('When enabled, your browser stores the') ?> <code>from_ignore=1</code> <?= t('flag in') ?> <code>localStorage</code> <?= t('and a cookie, so your own visits are excluded from analytics.') ?>
                </p>
            </div>
        </div>
        <label class="inline-flex items-center gap-3 cursor-pointer">
            <input type="checkbox" id="selfExcludeCheckbox" class="sr-only peer" <?= $selfExcluded ? 'checked' : '' ?>>
            <div class="relative w-11 h-6 bg-slate-300 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full rtl:peer-checked:after:-translate-x-full after:content-[''] after:absolute after:top-[2px] after:start-[2px] after:bg-white after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-emerald-600"></div>
            <span id="selfExcludeStatusText" class="text-sm font-semibold text-slate-800 dark:text-slate-200">
                <?= $selfExcluded ? t('On (my visits ignored)') : t('Off') ?>
            </span>
        </label>
    </div>

    <!-- Add / Edit Domain Form Panel -->
    <div id="domainFormCard" class="from-card p-5 sm:p-6 <?= ($openNew || $sites === []) ? '' : 'hidden' ?>">
        <div class="flex items-center justify-between mb-4">
            <h3 id="domainFormTitle" class="text-base font-bold text-slate-900 dark:text-white"><?= t('Register a new domain') ?></h3>
            <button type="button" id="cancelDomainFormBtn" class="text-xs font-medium text-slate-500 hover:text-slate-800 dark:hover:text-slate-200"><?= t('Close') ?></button>
        </div>
        <form id="domainForm" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <input type="hidden" name="site_id" id="formSiteId" value="">
            <div>
                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('Label') ?></label>
                <input type="text" name="name" id="formSiteName" placeholder="<?= Security::e(t('Main website')) ?>" class="from-input">
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('Domain') ?> *</label>
                <input type="text" name="domain" id="formSiteDomain" required placeholder="example.com" class="from-input">
                <p class="mt-1 text-[11px] text-slate-400"><?= t('Without https://, e.g. example.com') ?></p>
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('Timezone') ?></label>
                <select name="timezone" id="formSiteTz" class="from-input">
                    <?php foreach ($tzList as $tzCode => $tzLabel): ?>
                        <option value="<?= Security::e($tzCode) ?>"><?= Security::e($tzLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('Uptime monitor URL') ?></label>
                <input type="url" name="uptime_url" id="formUptimeUrl" placeholder="https://example.com/" class="from-input">
            </div>
            <div class="sm:col-span-2">
                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                    Custom CNAME / Proxy Domain
                    <?php if (!$canCustomCname): ?>
                        <span class="ml-1 from-badge bg-indigo-100 text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300">Premium</span>
                    <?php endif; ?>
                </label>
                <input type="text" name="custom_collector_domain" id="formCustomCname" <?= !$canCustomCname ? 'disabled' : '' ?> placeholder="<?= Security::e(t('stats.example.com (optional, Premium only)')) ?>" class="from-input">
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5"><?= t('Uptime failure threshold') ?></label>
                <select name="uptime_fail_threshold" id="formFailThreshold" class="from-input">
                    <option value="2"><?= t('2 consecutive failures') ?></option>
                    <option value="3" selected><?= t('3 consecutive failures (default)') ?></option>
                    <option value="4"><?= t('4 consecutive failures') ?></option>
                </select>
            </div>
            <div class="flex items-end gap-2">
                <button type="submit" id="saveDomainBtn" class="from-btn-primary flex-1"><?= t('Save domain') ?></button>
                <button type="button" id="resetDomainFormBtn" class="from-btn-secondary hidden"><?= t('Cancel edit') ?></button>
            </div>
        </form>
    </div>

    <!-- Sites List -->
    <?php if ($sites === []): ?>
        <div class="from-card p-10 text-center">
            <div class="mx-auto h-12 w-12 rounded-xl bg-emerald-50 text-emerald-600 dark:bg-emerald-950/50 dark:text-emerald-400 flex items-center justify-center mb-3">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"/></svg>
            </div>
            <h3 class="text-base font-bold text-slate-900 dark:text-white"><?= t('No domains registered yet') ?></h3>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400 max-w-md mx-auto">
                <?= t('Register your first domain to get a 16-character') ?> <code>site_key</code> <?= t('and the lightweight tracking snippet.') ?>
            </p>
        </div>
    <?php else: ?>
        <div class="grid gap-4">
            <?php foreach ($sites as $site): ?>
                <?php
                    $snippetInfo = \From\Services\SiteService::buildEmbedSnippet($site, $appUrl, $canCustomCname);
                    $isLocked = !empty($site['is_locked']);
                    $isActive = !empty($site['is_active']) && !$isLocked;
                ?>
                <div class="from-card min-w-0 overflow-hidden p-4 space-y-4 sm:p-5 <?= $isLocked ? 'border-amber-300/80 bg-amber-50/30 dark:border-amber-900/50 dark:bg-amber-950/10' : '' ?>" data-site-card="<?= (int) $site['id'] ?>">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="min-w-0 break-words text-base font-bold text-slate-900 dark:text-white"><?= Security::e((string) $site['name']) ?></h3>
                                <span class="min-w-0 break-all font-mono text-xs text-slate-500 dark:text-slate-400"><?= Security::e((string) $site['domain']) ?></span>
                                <?php if ($isLocked): ?>
                                    <span class="from-badge bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300"><?= t('Locked / archived') ?></span>
                                <?php else: ?>
                                    <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300"><?= t('Active') ?></span>
                                <?php endif; ?>
                                <span class="from-badge bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300"><?= Security::e((string) $site['timezone']) ?></span>
                            </div>
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-500 dark:text-slate-400">
                                <span class="min-w-0 break-all"><?= t('Site key') ?>: <strong class="font-mono text-slate-700 dark:text-slate-200"><?= Security::e((string) $site['site_key']) ?></strong></span>
                                <span><?= t('Pageviews this month') ?>: <strong class="tabular-nums text-slate-700 dark:text-slate-200"><?= number_format((int) $site['month_pageviews'], 0, ',', '.') ?></strong></span>
                                <?php if (!empty($site['custom_collector_domain'])): ?>
                                    <span>CNAME: <strong class="font-mono text-indigo-600 dark:text-indigo-400"><?= Security::e((string) $site['custom_collector_domain']) ?></strong></span>
                                <?php endif; ?>
                                <?php if ($site['latest_uptime'] !== null): ?>
                                    <span>Uptime: <strong class="<?= $site['latest_uptime']['status'] === 'up' ? 'text-emerald-600' : 'text-rose-600' ?>"><?= strtoupper((string) $site['latest_uptime']['status']) ?></strong> (<?= (int) $site['latest_uptime']['latency_ms'] ?>ms)</span>
                                <?php endif; ?>
                            </div>
                            <?php if ($isLocked && !empty($site['archive_reason'])): ?>
                                <p class="text-xs text-amber-700 dark:text-amber-300"><?= Security::e((string) $site['archive_reason']) ?></p>
                            <?php endif; ?>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <button type="button"
                                    class="from-btn-secondary py-1.5 text-xs edit-site-btn"
                                    data-site='<?= Security::e(json_encode([
                                        'id' => (int) $site['id'],
                                        'name' => (string) $site['name'],
                                        'domain' => (string) $site['domain'],
                                        'timezone' => (string) $site['timezone'],
                                        'uptime_url' => (string) ($site['uptime_url'] ?? ''),
                                        'uptime_fail_threshold' => (int) $site['uptime_fail_threshold'],
                                        'custom_collector_domain' => (string) ($site['custom_collector_domain'] ?? ''),
                                    ], JSON_UNESCAPED_UNICODE)) ?>'>
                                <?= t('Edit') ?>
                            </button>
                            <button type="button" class="from-btn-secondary py-1.5 text-xs regen-key-btn" data-site-id="<?= (int) $site['id'] ?>"><?= t('Rotate key') ?></button>
                            <button type="button" class="from-btn-danger py-1.5 text-xs delete-site-btn" data-site-id="<?= (int) $site['id'] ?>" data-domain="<?= Security::e((string) $site['domain']) ?>"><?= t('Delete') ?></button>
                        </div>
                    </div>

                    <!-- Tracking Snippet Box -->
                    <div class="min-w-0 rounded-xl border border-slate-200 bg-slate-900 p-3 text-slate-100 sm:p-3.5 dark:border-slate-800">
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                            <?php
                            $trackerFile = dirname(__DIR__, 3) . '/public/t.js';
                            $trackerBytes = is_file($trackerFile) ? (int) filesize($trackerFile) : 0;
                            $trackerGzip = 0;
                            if ($trackerBytes > 0 && function_exists('gzencode')) {
                                $trackerGzip = strlen((string) gzencode((string) file_get_contents($trackerFile), 9));
                            }
                            $trackerLabel = $trackerBytes > 0 ? number_format($trackerBytes / 1024, 1, ',', '.') . ' KB' : '~3 KB';
                            if ($trackerGzip > 0) {
                                $trackerLabel .= ' · ≈' . number_format($trackerGzip / 1024, 1, ',', '.') . ' KB gzip';
                            }
                            ?>
                            <span class="text-[11px] font-semibold uppercase tracking-wider text-emerald-400"><?= t('Snippet in <head> (:size)', ['size' => $trackerLabel]) ?></span>
                            <div class="flex items-center gap-2">
                                <a href="/demo?site_id=<?= (int) $site['id'] ?>" target="_blank" class="text-[11px] font-medium text-sky-300 hover:underline"><?= t('Test tracking') ?> &rarr;</a>
                                <button type="button" class="copy-snippet-btn rounded-md bg-emerald-500/20 px-2.5 py-1 text-[11px] font-semibold text-emerald-300 hover:bg-emerald-500/30" data-snippet="<?= Security::e($snippetInfo['snippet']) ?>">
                                    <?= t('Copy snippet') ?>
                                </button>
                            </div>
                        </div>
                        <pre class="max-w-full overflow-x-auto whitespace-pre-wrap break-all text-[11px] leading-relaxed font-mono text-emerald-200 sm:text-xs"><code class="break-all"><?= Security::e($snippetInfo['snippet']) ?></code></pre>
                    </div>

                    <!-- Share Link Row -->
                    <div class="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-slate-100 dark:border-slate-800 text-xs">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="font-semibold text-slate-700 dark:text-slate-300"><?= t('Share link (read-only)') ?>:</span>
                            <?php if (!$canShare): ?>
                                <span class="from-badge bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400"><?= t('Available on Starter & Premium') ?></span>
                                <a href="/app/billing" class="font-medium text-emerald-600 hover:underline dark:text-emerald-400"><?= t('Upgrade plan') ?></a>
                            <?php elseif (!empty($site['share_url'])): ?>
                                <a href="<?= Security::e((string) $site['share_url']) ?>" target="_blank" class="min-w-0 break-all font-mono text-emerald-600 hover:underline dark:text-emerald-400"><?= Security::e((string) $site['share_url']) ?></a>
                                <button type="button" class="from-btn-secondary py-1 px-2.5 text-[11px] copy-text-btn" data-text="<?= Security::e((string) $site['share_url']) ?>"><?= t('Copy') ?></button>
                                <button type="button" class="from-btn-danger py-1 px-2.5 text-[11px] revoke-share-btn" data-site-id="<?= (int) $site['id'] ?>"><?= t('Revoke link') ?></button>
                            <?php else: ?>
                                <button type="button" class="from-btn-secondary py-1 px-2.5 text-[11px] create-share-btn" data-site-id="<?= (int) $site['id'] ?>"><?= t('Create share link') ?></button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
