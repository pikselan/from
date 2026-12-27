<?php

declare(strict_types=1);

use From\Core\Security;
use From\Services\SeoAuditService;

/** @var array<string, mixed> $user */
/** @var list<array<string, mixed>> $sites */
/** @var ?array<string, mixed> $activeSite */
/** @var array<string, mixed> $plan */

$csrfToken = Security::csrfToken();
$history = $activeSite !== null ? SeoAuditService::getHistory((int) $activeSite['id'], 15) : [];
$latest = $history[0] ?? null;
$latestIssues = $latest !== null && !empty($latest['issues_json']) ? (json_decode((string) $latest['issues_json'], true) ?: []) : [];
$latestMeta = $latest !== null && !empty($latest['meta_json']) ? (json_decode((string) $latest['meta_json'], true) ?: []) : [];
$top404 = $latestMeta['top_404_paths'] ?? [];

$score = $latest !== null ? (int) $latest['score'] : null;
$scoreColor = $score === null ? 'text-slate-400' : ($score >= 80 ? 'text-emerald-600 dark:text-emerald-400' : ($score >= 60 ? 'text-amber-500' : 'text-rose-600 dark:text-rose-400'));
$manualLimit = (int) ($plan['security_manual_per_day'] ?? 1);
$scheduleLabel = $plan['seo_auto_schedule'] === 'frequent' ? t('Automatic daily/weekly') : ($plan['seo_auto_schedule'] === 'weekly' ? t('Automatic weekly') : t('Manual once a day (Free)'));
?>

<?php if ($activeSite === null): ?>
    <div class="from-card p-8 text-center text-sm text-slate-500"><?= t('Add a domain first from the Domains & Snippet page.') ?></div>
<?php else: ?>

<div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between mb-6">
    <div>
        <h2 class="text-lg font-bold text-slate-900 dark:text-white">SEO Diagnostic Lite — <?= Security::e((string) $activeSite['domain']) ?></h2>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            <?= t('Plan') ?> <?= Security::e((string) $plan['name']) ?> &middot; <?= t('Schedule:') ?> <strong><?= Security::e($scheduleLabel) ?></strong> &middot; <?= t('Manual limit:') ?> <?= $manualLimit ?>x/<?= t('day') ?> &middot; <?= t('SSRF-guarded.') ?>
        </p>
    </div>
    <button type="button" id="runSeoAuditBtn" class="from-btn-primary text-xs shrink-0"
            data-site-id="<?= (int) $activeSite['id'] ?>" data-csrf="<?= Security::e($csrfToken) ?>">
        <?= t('Run SEO audit now') ?>
    </button>
</div>

<?php if ($latest === null): ?>
    <div class="from-card p-8 text-center space-y-3">
        <p class="text-sm text-slate-500 dark:text-slate-400"><?= t('No SEO audit results for this domain yet.') ?></p>
        <p class="text-xs text-slate-400"><?= t('Click "Run SEO audit now" to check the title, meta description, canonical, robots.txt, sitemap.xml, Open Graph, H1, and 404 traffic.') ?></p>
    </div>
<?php else: ?>

<div class="grid gap-5 lg:grid-cols-3 mb-6">
    <!-- Score Overview -->
    <div class="from-card p-6 flex flex-col items-center justify-center text-center">
        <div class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= t('SEO Lite score') ?></div>
        <div class="mt-2 text-5xl font-extrabold tabular-nums <?= $scoreColor ?>"><?= (int) $latest['score'] ?><span class="text-xl font-medium text-slate-400">/100</span></div>
        <div class="mt-2 text-xs text-slate-500 dark:text-slate-400">
            HTTP <?= (int) $latest['status_code'] ?> &middot; Dicek <?= Security::e((string) $latest['checked_at']) ?> UTC
        </div>
        <div class="mt-2 font-mono text-[11px] text-slate-400 break-all"><?= Security::e((string) $latest['target_url']) ?></div>
    </div>

    <!-- Checklist Grid -->
    <div class="from-card p-6 lg:col-span-2">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-4"><?= t('On-page elements & crawlability summary') ?></h3>
        <div class="grid gap-3 sm:grid-cols-2 text-xs">
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800">
                <div class="text-slate-400">&lt;title&gt; (<?= (int) $latest['title_len'] ?> <?= t('characters') ?>)</div>
                <div class="mt-1 font-medium text-slate-800 dark:text-slate-200"><?= !empty($latestMeta['title']) ? Security::e((string) $latestMeta['title']) : '<span class="text-rose-500">' . t('Not found') . '</span>' ?></div>
            </div>
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800">
                <div class="text-slate-400">Meta Description (<?= (int) $latest['meta_desc_len'] ?> <?= t('characters') ?>)</div>
                <div class="mt-1 font-medium text-slate-800 dark:text-slate-200"><?= !empty($latestMeta['meta_description']) ? Security::e((string) $latestMeta['meta_description']) : '<span class="text-rose-500">' . t('Not found') . '</span>' ?></div>
            </div>
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800 flex items-center justify-between">
                <span>Canonical URL</span>
                <span class="from-badge <?= (int) $latest['has_canonical'] === 1 ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' ?>">
                    <?= (int) $latest['has_canonical'] === 1 ? 'Ada' : 'Belum ada' ?>
                </span>
            </div>
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800 flex items-center justify-between">
                <span>Tag &lt;h1&gt;</span>
                <span class="from-badge <?= (int) $latest['h1_count'] === 1 ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' ?>">
                    <?= (int) $latest['h1_count'] ?> ditemukan
                </span>
            </div>
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800 flex items-center justify-between">
                <span>/robots.txt</span>
                <span class="from-badge <?= (int) $latest['robots_txt_ok'] === 1 ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' ?>">
                    <?= (int) $latest['robots_txt_ok'] === 1 ? 'OK (200)' : 'Tidak tersedia' ?>
                </span>
            </div>
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800 flex items-center justify-between">
                <span>/sitemap.xml</span>
                <span class="from-badge <?= (int) $latest['sitemap_ok'] === 1 ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' ?>">
                    <?= (int) $latest['sitemap_ok'] === 1 ? 'OK (Valid XML)' : 'Tidak ditemukan' ?>
                </span>
            </div>
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800 flex items-center justify-between">
                <span><?= t('Robots / noindex directives') ?></span>
                <span class="from-badge <?= empty($latestMeta['noindex']) ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300' ?>">
                    <?= empty($latestMeta['noindex']) ? 'Indexable' : 'NOINDEX!' ?>
                </span>
            </div>
            <div class="rounded-lg border border-slate-100 p-3 dark:border-slate-800 flex items-center justify-between">
                <span>Open Graph (og:title/desc)</span>
                <span class="from-badge <?= (!empty($latestMeta['open_graph']['title']) && !empty($latestMeta['open_graph']['description'])) ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300' ?>">
                    <?= (!empty($latestMeta['open_graph']['title']) && !empty($latestMeta['open_graph']['description'])) ? 'Lengkap' : 'Perlu dilengkapi' ?>
                </span>
            </div>
        </div>
    </div>
</div>

<!-- Issues & 404 Cross-Reference -->
<div class="grid gap-5 lg:grid-cols-3 mb-6">
    <div class="from-card p-5 lg:col-span-2">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-4"><?= t('SEO fix recommendations') ?></h3>
        <?php if ($latestIssues === []): ?>
            <div class="py-6 text-center text-xs text-emerald-600 dark:text-emerald-400"><?= t('No critical SEO issues detected. Keep it up!') ?></div>
        <?php else: ?>
            <div class="space-y-3">
                <?php foreach ($latestIssues as $iss): ?>
                    <div class="rounded-xl border border-slate-200/80 p-3.5 dark:border-slate-800 text-xs">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-slate-900 dark:text-white"><?= Security::e((string) ($iss['message'] ?? '')) ?></span>
                            <span class="from-badge bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300 uppercase shrink-0"><?= Security::e((string) ($iss['severity'] ?? 'info')) ?></span>
                        </div>
                        <p class="mt-1 text-slate-500 dark:text-slate-400"><?= Security::e((string) ($iss['recommendation'] ?? '')) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="from-card p-5">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3"><?= t('404 traffic (30 days)') ?></h3>
        <?php if ($top404 === []): ?>
            <p class="text-xs text-slate-400"><?= t('No 404 traffic spike on this domain.') ?></p>
        <?php else: ?>
            <div class="space-y-2 text-xs">
                <?php foreach ($top404 as $r404): ?>
                    <div class="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2 dark:bg-slate-900">
                        <span class="font-mono truncate text-slate-700 dark:text-slate-300"><?= Security::e((string) $r404['path']) ?></span>
                        <span class="font-semibold tabular-nums text-amber-600 dark:text-amber-400"><?= (int) $r404['hits'] ?> hits</span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php endif; ?>

<!-- History Table -->
<div class="from-card p-5">
    <h3 class="text-sm font-semibold text-slate-900 dark:text-white mb-3"><?= t('SEO audit history') ?></h3>
    <?php if ($history === []): ?>
        <p class="text-xs text-slate-400"><?= t('No history stored yet.') ?></p>
    <?php else: ?>
        <div class="overflow-x-auto">
            <div class="-mx-1 overflow-x-auto pb-1">
                <table class="w-full min-w-[26rem] text-left text-xs">
                <thead>
                    <tr class="border-b border-slate-200 text-slate-500 dark:border-slate-800">
                        <th class="py-2 pr-3"><?= t('Time (UTC)') ?></th>
                        <th class="py-2 pr-3">HTTP</th>
                        <th class="py-2 pr-3"><?= t('Score') ?></th>
                        <th class="py-2 pr-3">Title / Desc</th>
                        <th class="py-2 pr-3">Canonical</th>
                        <th class="py-2 pr-3">Robots / Sitemap</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800/70">
                    <?php foreach ($history as $h): ?>
                        <tr>
                            <td class="py-2 pr-3 font-mono text-[11px]"><?= Security::e((string) $h['checked_at']) ?></td>
                            <td class="py-2 pr-3"><?= (int) $h['status_code'] ?></td>
                            <td class="py-2 pr-3 font-bold tabular-nums"><?= (int) $h['score'] ?>/100</td>
                            <td class="py-2 pr-3 tabular-nums"><?= (int) $h['title_len'] ?> / <?= (int) $h['meta_desc_len'] ?> char</td>
                            <td class="py-2 pr-3"><?= (int) $h['has_canonical'] === 1 ? 'OK' : '-' ?></td>
                            <td class="py-2 pr-3"><?= ((int) $h['robots_txt_ok'] === 1 ? 'robots OK' : 'robots -') . ' / ' . ((int) $h['sitemap_ok'] === 1 ? 'sitemap OK' : 'sitemap -') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
(function () {
    var btn = document.getElementById('runSeoAuditBtn');
    if (!btn) return;
    btn.addEventListener('click', function () {
        var sid = parseInt(btn.getAttribute('data-site-id'), 10);
        var csrf = btn.getAttribute('data-csrf');
        btn.disabled = true;
        btn.textContent = 'Memeriksa (SSRF-Guarded)...';
        fetch('/api/audit-run.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ site_id: sid, type: 'seo', _csrf: csrf })
        }).then(function (r) { return r.json().then(function (j) { return { status: r.status, body: j }; }); })
          .then(function (res) {
              if (res.body.ok) {
                  if (window.FromApp) window.FromApp.toast('Audit SEO selesai (skor ' + res.body.audit.score + '/100).', 'success');
                  setTimeout(function () { window.location.reload(); }, 500);
              } else {
                  if (window.FromApp) window.FromApp.toast((res.body.error && res.body.error.message) || 'Audit gagal.', 'error');
                  btn.disabled = false;
                  btn.textContent = <?= json_encode(t('Run SEO audit now')) ?>;
              }
          }).catch(function () {
              btn.disabled = false;
              btn.textContent = <?= json_encode(t('Run SEO audit now')) ?>;
          });
    });
})();
</script>
<?php endif; ?>
