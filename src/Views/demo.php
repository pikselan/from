<?php

declare(strict_types=1);

use From\Core\Brand;
use From\Core\I18n;
use From\Core\Security;
use From\Services\SettingsService;

/** @var string $siteKey */
/** @var string $domainLabel */
/** @var string $appUrl */

$hostNow = Security::normalizeDomain((string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8080'));
$normDomain = Security::normalizeDomain($domainLabel);
$hostMatches = ($hostNow !== '' && $normDomain !== '' && ($hostNow === $normDomain || preg_replace('/:\\d+$/', '', $hostNow) === $normDomain));
$csrfToken = Security::csrfToken();
$isLoggedIn = !empty($_SESSION['user_id']);
?>
<!DOCTYPE html>
<html lang="<?= I18n::htmlLang() ?>" class="h-full">
<head>
    <meta charset="UTF-8">
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="icon" type="image/png" sizes="192x192" href="/favicon-192.png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e(Brand::title(t('Live tracking tester'))) ?></title>
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('from_theme');
                if (saved === 'dark' || (!saved && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="<?= \From\Core\Asset::url('/assets/css/app.css') ?>">
    <?php if ($siteKey !== '' && $hostMatches): ?>
        <script defer data-site-id="<?= Security::e($siteKey) ?>" src="/t.js"></script>
    <?php endif; ?>
</head>
<body class="min-h-full bg-slate-50 font-sans antialiased text-slate-900 dark:bg-[#0b1210] dark:text-slate-100">
    <header class="border-b border-slate-200 bg-white/90 backdrop-blur dark:border-slate-800 dark:bg-[#0e1614]/90">
        <div class="mx-auto flex max-w-5xl items-center justify-between px-4 py-3.5 sm:px-6">
            <div class="flex items-center gap-3">
                <a href="/" class="flex items-center gap-2">
                    <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-600 text-white font-bold">F</span>
                    <span class="font-bold text-slate-900 dark:text-white"><?= Security::e(SettingsService::appName()) ?></span>
                </a>
                <span class="text-slate-300 dark:text-slate-700">/</span>
                <span class="text-sm font-medium text-slate-600 dark:text-slate-300"><?= t('Live tracking tester') ?></span>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" id="themeToggleBtn" class="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800" title="<?= Security::e(t('Toggle light / dark mode')) ?>" aria-label="<?= Security::e(t('Toggle light / dark mode')) ?>">
                    <svg class="h-4 w-4 hidden dark:block" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                    <svg class="h-4 w-4 block dark:hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
                </button>
                <?php $variant = 'bare'; require __DIR__ . '/partials/lang-switcher.php'; ?>
                <?php if ($isLoggedIn): ?>
                    <a href="/app" class="from-btn-primary text-xs"><?= t('Open analytics dashboard') ?></a>
                <?php else: ?>
                    <a href="/login?demo=1" class="from-btn-primary text-xs"><?= t('Sign in to the demo account') ?></a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <main class="mx-auto max-w-5xl px-4 py-8 sm:px-6 space-y-6">
        <div class="from-card p-5 sm:p-6">
            <div class="flex items-start gap-3">
                <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </span>
                <div class="min-w-0">
                    <h2 class="text-sm font-semibold text-slate-900 dark:text-white"><?= t('What is this page for?') ?></h2>
                    <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-400">
                        <?= t('This is a real testing tool shipped with every installation — not demo-only content. It loads the production snippet, sends controlled events to POST /api/collect.php, and prints the raw collector response so you can verify tracking, origin validation, bot filtering, and self-exclusion before deploying to your own site. It uses the site key of the domain selected in your dashboard, so it works for any registered domain.') ?>
                    </p>
                    <p class="mt-2 text-[11px] text-slate-500 dark:text-slate-400">
                        <?= t('Tip: sign in, open this page from the header, then press the test buttons while watching the response log below.') ?>
                    </p>
                </div>
            </div>
        </div>

        <div class="from-card p-6">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-bold tracking-tight text-slate-900 dark:text-white"><?= t('Test the tracking snippet & collector live') ?></h1>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                        <?= t('This page loads the real snippet') ?> <code class="rounded bg-slate-100 px-1.5 py-0.5 text-xs dark:bg-slate-800">&lt;script defer data-site-id="..." src="/t.js"&gt;&lt;/script&gt;</code>
                        <?= t('and exercises the hard invariants against the live collector.') ?>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span id="selfExcludeBadge" class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300">
                        Tracking Aktif
                    </span>
                    <button type="button" id="toggleSelfExcludeBtn" class="from-btn-secondary text-xs">
                        Toggle Self-Exclusion
                    </button>
                </div>
            </div>

            <div class="mt-6 grid gap-4 sm:grid-cols-3">
                <div class="rounded-xl border border-slate-200/80 p-4 dark:border-slate-800">
                    <div class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Current browser host') ?></div>
                    <div class="mt-1 font-mono text-sm font-semibold text-slate-900 dark:text-white break-all" id="currentHostLabel">
                        <?= Security::e($hostNow !== '' ? $hostNow : 'localhost') ?>
                    </div>
                </div>
                <div class="rounded-xl border border-slate-200/80 p-4 dark:border-slate-800">
                    <div class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Registered domain & site key') ?></div>
                    <div class="mt-1 font-mono text-sm font-semibold text-slate-900 dark:text-white break-all">
                        <?= Security::e($domainLabel) ?>
                    </div>
                    <div class="mt-0.5 font-mono text-xs text-emerald-600 dark:text-emerald-400">
                        <?= Security::e($siteKey !== '' ? $siteKey : t('No site key yet')) ?>
                    </div>
                </div>
                <div class="rounded-xl border border-slate-200/80 p-4 dark:border-slate-800">
                    <div class="text-xs font-medium text-slate-500 dark:text-slate-400"><?= t('Origin validation (invariant #4)') ?></div>
                    <div class="mt-1">
                        <?php if ($hostMatches): ?>
                            <span class="from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300"><?= t('Origin matches (active)') ?></span>
                        <?php else: ?>
                            <span class="from-badge bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300"><?= t('Origin not registered') ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="mt-1 text-xs text-slate-500 dark:text-slate-400"><?= t('Strict CORS without the') ?> <code>*</code> <?= t('wildcard') ?></div>
                </div>
            </div>

            <?php if (!$hostMatches && $siteKey !== ''): ?>
                <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-200">
                    <div class="font-semibold"><?= t('Strict origin validation is on (invariant #4)') ?></div>
                    <p class="mt-1 text-xs leading-relaxed">
                        <?= t('The current browser host') ?> (<strong id="originHostInline"><?= Security::e($hostNow) ?></strong>) <?= t('does not match the registered domain') ?>
                        (<strong><?= Security::e($domainLabel) ?></strong>). <?= t('To let this preview host hit the collector without loosening the origin rule:') ?>
                    </p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <?php if ($isLoggedIn): ?>
                            <button type="button" id="registerPreviewHostBtn" class="from-btn-primary text-xs">
                                Daftarkan Host Preview Ini untuk Uji Live
                            </button>
                        <?php else: ?>
                            <a href="/login?demo=1" class="from-btn-primary text-xs"><?= t('Sign in to the demo & register the preview host') ?></a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Interactive Test Actions -->
        <div class="from-card p-6 space-y-4">
            <h2 class="text-base font-semibold text-slate-900 dark:text-white"><?= t('Collector API test controls') ?> (<code>POST /api/collect.php</code>)</h2>
            <div class="flex flex-wrap gap-2.5">
                <button type="button" id="btnPageview" class="from-btn-primary text-xs">1. <?= t('Send test pageview') ?></button>
                <button type="button" id="btnCustomEvent" class="from-btn-secondary text-xs">2. <?= t('Send custom event (Premium)') ?></button>
                <button type="button" id="btnHeartbeat" class="from-btn-secondary text-xs">3. <?= t('Send active heartbeat (+15s)') ?></button>
                <button type="button" id="btn404" class="from-btn-secondary text-xs">4. <?= t('Send 404 event') ?></button>
                <button type="button" id="btnSelfExcluded" class="from-btn-secondary text-xs">5. <?= t('Test self-exclusion header') ?></button>
                <button type="button" id="btnBotTest" class="from-btn-secondary text-xs">6. <?= t('Test bot filter') ?></button>
            </div>
            <p class="text-xs text-slate-500 dark:text-slate-400">
                <?= t('Note: the daily IP hash uses') ?> <code>SHA256(IP + UserAgent + site_id + YYYY-MM-DD + server_salt)</code>.
                <?= t('Raw IPs are never stored in the') ?> <code>raw_events</code> <?= t('table.') ?>
            </p>
        </div>

        <!-- Live Request Console -->
        <div class="from-card p-6 space-y-3">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-slate-900 dark:text-white"><?= t('Collector response log (real time)') ?></h2>
                <button type="button" id="clearLogBtn" class="from-btn-ghost text-xs"><?= t('Clear log') ?></button>
            </div>
            <div id="collectorLog" class="min-h-[180px] max-h-[360px] min-w-0 overflow-y-auto overflow-x-hidden rounded-xl bg-slate-950 p-3 font-mono text-[11px] leading-relaxed text-emerald-300 space-y-2 sm:p-4 sm:text-xs">
                <div class="text-slate-400"><?= t('Waiting for interaction... When the origin matches, the') ?> <code>/t.js</code> <?= t('snippet sends pageviews and heartbeats while this tab is visible.') ?></div>
            </div>
        </div>
    </main>

    <script>
    (function () {
        var SITE_KEY = <?= json_encode($siteKey) ?>;
        var CSRF = <?= json_encode($csrfToken) ?>;
        var logEl = document.getElementById('collectorLog');
        var selfBadge = document.getElementById('selfExcludeBadge');

        function isExcluded() {
            try {
                return localStorage.getItem('from_ignore') === '1' || /(?:^|;\s*)from_ignore=1(?:;|$)/.test(document.cookie);
            } catch (e) { return false; }
        }

        function refreshBadge() {
            if (!selfBadge) return;
            if (isExcluded()) {
                selfBadge.textContent = <?= json_encode(t('Self-excluded (from_ignore=1)')) ?>;
                selfBadge.className = 'from-badge bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300';
            } else {
                selfBadge.textContent = <?= json_encode(t('Tracking active')) ?>;
                selfBadge.className = 'from-badge bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300';
            }
        }

        function appendLog(label, data, ok) {
            var line = document.createElement('div');
            line.className = 'break-words whitespace-pre-wrap border-b border-slate-800/80 pb-1.5 ' + (ok ? 'text-emerald-300' : 'text-rose-300');
            var ts = new Date().toLocaleTimeString((document.documentElement.lang || 'en').toLowerCase().indexOf('id') === 0 ? 'id-ID' : 'en-US');
            line.textContent = '[' + ts + '] ' + label + ' -> ' + (typeof data === 'string' ? data : JSON.stringify(data));
            logEl.appendChild(line);
            logEl.scrollTop = logEl.scrollHeight;
        }

        function sendEvent(label, payload, extraHeaders) {
            if (!SITE_KEY) {
                appendLog(label, <?= json_encode(t('No active site key. Register a domain first.')) ?>, false);
                return;
            }
            var headers = { 'Content-Type': 'application/json' };
            if (extraHeaders) {
                Object.keys(extraHeaders).forEach(function (k) { headers[k] = extraHeaders[k]; });
            }
            fetch('/api/collect.php', {
                method: 'POST',
                headers: headers,
                body: JSON.stringify(payload)
            }).then(function (r) {
                return r.text().then(function (txt) {
                    var parsed;
                    try { parsed = JSON.parse(txt); } catch (e) { parsed = txt; }
                    appendLog(label + ' [HTTP ' + r.status + ']', parsed, r.ok);
                });
            }).catch(function (err) {
                appendLog(label, String(err), false);
            });
        }

        var sessionId = 'demo_' + Math.random().toString(36).slice(2, 10);

        document.getElementById('btnPageview').addEventListener('click', function () {
            sendEvent('Pageview', { site_key: SITE_KEY, sid: sessionId, t: 'pageview', p: '/demo?utm_source=live_tester&utm_medium=interactive&utm_campaign=fase2', r: 'https://google.com/' });
        });
        document.getElementById('btnCustomEvent').addEventListener('click', function () {
            sendEvent('Custom Event', { site_key: SITE_KEY, sid: sessionId, t: 'custom', n: 'demo_trial_click', p: '/demo' });
        });
        document.getElementById('btnHeartbeat').addEventListener('click', function () {
            sendEvent('Heartbeat', { site_key: SITE_KEY, sid: sessionId, t: 'heartbeat', p: '/demo', d: 15 });
        });
        document.getElementById('btn404').addEventListener('click', function () {
            sendEvent('404 Event', { site_key: SITE_KEY, sid: sessionId, t: '404', p: '/halaman-tidak-ada-demo' });
        });
        document.getElementById('btnSelfExcluded').addEventListener('click', function () {
            sendEvent('Self-Exclusion', { site_key: SITE_KEY, sid: sessionId, t: 'pageview', p: '/demo', self_excluded: true });
        });
        document.getElementById('btnBotTest').addEventListener('click', function () {
            sendEvent('Bot Filter', { site_key: SITE_KEY, sid: sessionId, t: 'pageview', p: '/demo', wd: true });
        });

        document.getElementById('toggleSelfExcludeBtn').addEventListener('click', function () {
            var next = !isExcluded();
            try {
                if (next) {
                    localStorage.setItem('from_ignore', '1');
                    document.cookie = 'from_ignore=1; path=/; SameSite=Lax';
                } else {
                    localStorage.removeItem('from_ignore');
                    document.cookie = 'from_ignore=; path=/; Max-Age=0; SameSite=Lax';
                }
            } catch (e) {}
            fetch('/api/sites.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                body: JSON.stringify({ action: 'self_exclusion', exclude: next, _csrf: CSRF })
            }).then(function (r) { return r.json(); }).then(function (j) {
                appendLog('Toggle Self-Exclusion', j, true);
                refreshBadge();
            }).catch(function (e) { appendLog('Toggle Self-Exclusion', String(e), false); });
        });

        var regBtn = document.getElementById('registerPreviewHostBtn');
        if (regBtn) {
            regBtn.addEventListener('click', function () {
                var rawHost = window.location.host;
                regBtn.disabled = true;
                regBtn.textContent = <?= json_encode(t('Registering...')) ?>;
                fetch('/api/sites.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                    body: JSON.stringify({ action: 'create', domain: rawHost, timezone: 'Asia/Jakarta', _csrf: CSRF })
                }).then(function (r) { return r.json(); }).then(function (j) {
                    if (j.ok && j.site) {
                        window.location.href = '/demo?site_id=' + j.site.id;
                    } else {
                        appendLog('Daftar Host Preview', j, false);
                        regBtn.disabled = false;
                        regBtn.textContent = <?= json_encode(t('Register this preview host for live testing')) ?>;
                    }
                }).catch(function (err) {
                    appendLog('Daftar Host Preview', String(err), false);
                    regBtn.disabled = false;
                });
            });
        }

        document.getElementById('clearLogBtn').addEventListener('click', function () { logEl.innerHTML = ''; });
        document.getElementById('themeToggleBtn').addEventListener('click', function () {
            document.documentElement.classList.toggle('dark');
            try { localStorage.setItem('from_theme', document.documentElement.classList.contains('dark') ? 'dark' : 'light'); } catch (e) {}
        });

        refreshBadge();
    })();
    </script>
</body>
</html>
