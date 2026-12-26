<?php
use From\Analytics;
use From\Database;
use From\Sites;
/** @var array $user */
$uid = (int) $user['id'];
$activeSites = array_values(array_filter(Sites::allForUser($uid), function ($s) { return (bool) $s['is_active']; }));
$selId = isset($_GET['site_id']) && (int) $_GET['site_id'] > 0 ? (int) $_GET['site_id'] : ($activeSites ? (int) $activeSites[0]['id'] : 0);
$ids = $selId ? [$selId] : Analytics::siteIdsForUser($uid);
$sec = $selId ? Database::one('SELECT * FROM security_audits WHERE site_id = ? ORDER BY checked_at DESC LIMIT 1', [$selId]) : null;
$seo = $selId ? Database::one('SELECT * FROM seo_audits WHERE site_id = ? ORDER BY checked_at DESC LIMIT 1', [$selId]) : null;
$secHist = $ids ? Database::all('SELECT sa.*, s.domain FROM security_audits sa JOIN sites s ON s.id=sa.site_id WHERE sa.site_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY sa.checked_at DESC LIMIT 8', $ids) : [];
$seoHist = $ids ? Database::all('SELECT sa.*, s.domain FROM seo_audits sa JOIN sites s ON s.id=sa.site_id WHERE sa.site_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY sa.checked_at DESC LIMIT 8', $ids) : [];
$secIssues = $sec ? (json_decode((string) $sec['issues_json'], true) ?: []) : [];
$seoIssues = $seo ? (json_decode((string) $seo['issues_json'], true) ?: []) : [];
$secHeaders = $sec ? (json_decode((string) $sec['headers_json'], true) ?: []) : [];
$nf = $ids ? Analytics::notFoundPaths($ids, gmdate('Y-m-d', strtotime('-29 days')), gmdate('Y-m-d'), 10) : [];
$gradeColor = [
    'A' => 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-500/15 dark:text-emerald-300 dark:border-emerald-800',
    'B' => 'bg-teal-50 text-teal-700 border-teal-200 dark:bg-teal-500/15 dark:text-teal-300 dark:border-teal-800',
    'C' => 'bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-500/15 dark:text-amber-300 dark:border-amber-800',
    'D' => 'bg-orange-50 text-orange-700 border-orange-200 dark:bg-orange-500/15 dark:text-orange-300 dark:border-orange-800',
    'F' => 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-500/15 dark:text-rose-300 dark:border-rose-800',
];
$sevClass = ['error' => 'text-rose-600 dark:text-rose-400', 'warn' => 'text-amber-600 dark:text-amber-400', 'info' => 'text-sky-600 dark:text-sky-400'];
?>
<div class="space-y-6">
    <?php if (!$activeSites): ?>
        <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center dark:border-slate-700 dark:bg-slate-900"><p class="text-sm text-slate-500">Tambahkan domain aktif untuk menjalankan diagnostik.</p><a href="<?= e(from_url('domains')) ?>" class="mt-4 inline-block rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Kelola Domain</a></div>
    <?php else: ?>
    <div class="flex flex-wrap items-center gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <form method="get"><select name="site_id" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs dark:border-slate-700 dark:bg-slate-950">
            <?php foreach ($activeSites as $s): ?><option value="<?= (int) $s['id'] ?>" <?= $selId === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['domain']) ?></option><?php endforeach; ?>
        </select><button type="submit" class="ml-2 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white dark:bg-indigo-600">Pilih</button></form>
        <button type="button" id="run-audit" data-site="<?= $selId ?>" class="ml-auto rounded-xl bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700">▶ Jalankan Audit Manual</button>
    </div>
    <p class="text-[11px] text-slate-400">Audit ringan & alerting — bukan pengganti Search Console atau pentest penuh. Free dibatasi 1×/24 jam; Starter mingguan; Premium harian (audit manual 1×/jam). Semua probe memblokir IP privat/metadata, timeout ≤10 detik, respons ≤1 MB.</p>

    <!-- Tabs -->
    <div class="flex gap-2 border-b border-slate-200 pb-2 dark:border-slate-800">
        <button type="button" data-tab="security" data-tab-group="audit" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white">Security & TLS</button>
        <button type="button" data-tab="seo" data-tab-group="audit" class="rounded-lg px-3 py-1.5 text-xs font-semibold text-slate-500">SEO Diagnostic Lite</button>
        <button type="button" data-tab="hygiene" data-tab-group="audit" class="rounded-lg px-3 py-1.5 text-xs font-semibold text-slate-500">404 / Traffic Hygiene</button>
    </div>

    <!-- Security panel -->
    <div data-tab-panel="security" data-tab-group="audit" class="space-y-4">
        <?php if (!$sec): ?>
            <div class="rounded-2xl border border-dashed border-slate-200 bg-white p-10 text-center text-sm text-slate-400 dark:border-slate-800 dark:bg-slate-900">Belum ada audit keamanan. Klik "Jalankan Audit Manual" atau tunggu cron.</div>
        <?php else: ?>
            <div class="grid gap-4 lg:grid-cols-3">
                <div class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="text-xs font-semibold text-slate-400">Skor Keamanan</div>
                    <div class="mt-3 flex items-center gap-3"><span class="flex h-16 w-16 items-center justify-center rounded-2xl border text-3xl font-black <?= e($gradeColor[$sec['grade']] ?? $gradeColor['F']) ?>"><?= e($sec['grade']) ?></span><div><div class="text-2xl font-extrabold"><?= (int) $sec['score'] ?><span class="text-sm font-medium text-slate-400">/100</span></div><div class="text-[11px] text-slate-400">Check terakhir: <?= e($sec['checked_at']) ?> UTC</div></div></div>
                </div>
                <div class="rounded-2xl border border-slate-200 bg-white p-5 text-xs dark:border-slate-800 dark:bg-slate-900">
                    <div class="font-bold">HTTPS & TLS</div>
                    <div class="mt-3 space-y-2"><div class="flex justify-between"><span class="text-slate-500">Redirect HTTP→HTTPS</span><span class="font-semibold <?= (bool) $sec['https_redirect'] ? 'text-emerald-600' : 'text-rose-600' ?>"><?= (bool) $sec['https_redirect'] ? '✓ Aktif' : '✗ Tidak ada' ?></span></div>
                    <div class="flex justify-between"><span class="text-slate-500">Sertifikat berakhir</span><span class="font-semibold"><?= e($sec['ssl_expires_at'] ?: 'Tidak terdeteksi') ?></span></div></div>
                </div>
                <div class="rounded-2xl border border-slate-200 bg-white p-5 text-xs dark:border-slate-800 dark:bg-slate-900">
                    <div class="font-bold">Header yang diperiksa</div>
                    <div class="mt-3 space-y-1.5">
                        <?php foreach ($secHeaders as $k => $v): ?><div class="flex items-center justify-between gap-2"><span class="truncate text-slate-500"><?= e(str_replace('-', ' ', $k)) ?></span><span class="<?= $v ? 'text-emerald-600' : 'text-rose-500' ?>"><?= $v ? '✓' : '✗' ?></span></div><?php endforeach; ?>
                    </div>
                </div>
            </div>
            <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <h3 class="text-sm font-bold">Temuan & Rekomendasi (<?= count($secIssues) ?>)</h3>
                <?php if (!$secIssues): ?><p class="mt-3 text-xs text-emerald-600">✓ Seluruh pemeriksaan lulus.</p><?php else: ?>
                    <ul class="mt-3 space-y-3">
                        <?php foreach ($secIssues as $is): ?>
                            <li class="rounded-xl border border-slate-100 p-3 text-xs dark:border-slate-800"><div class="font-semibold <?= e($sevClass[$is['severity']] ?? '') ?>"><?= e(strtoupper((string) $is['severity'])) ?> · <?= e($is['message']) ?></div><div class="mt-1 text-slate-500">→ <?= e($is['recommendation']) ?></div></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>

    <!-- SEO panel -->
    <div data-tab-panel="seo" data-tab-group="audit" class="hidden space-y-4">
        <?php if (!$seo): ?>
            <div class="rounded-2xl border border-dashed border-slate-200 bg-white p-10 text-center text-sm text-slate-400 dark:border-slate-800 dark:bg-slate-900">Belum ada audit SEO. Jalankan audit manual atau tunggu cron.</div>
        <?php else: ?>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">HTTP Status</div><div class="mt-1 text-xl font-extrabold"><?= e($seo['status_code'] ?: '—') ?></div></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">Title / Meta Desc</div><div class="mt-1 text-xl font-extrabold"><?= (int) $seo['title_len'] ?> / <?= (int) $seo['meta_desc_len'] ?></div></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">H1 / Canonical</div><div class="mt-1 text-xl font-extrabold"><?= (int) $seo['h1_count'] ?> / <?= (bool) $seo['has_canonical'] ? '✓' : '✗' ?></div></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><div class="text-[11px] text-slate-400">robots.txt / sitemap.xml</div><div class="mt-1 text-xl font-extrabold"><?= (bool) $seo['robots_txt_ok'] ? '✓' : '✗' ?> / <?= (bool) $seo['sitemap_ok'] ? '✓' : '✗' ?></div></div>
            </div>
            <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <h3 class="text-sm font-bold">Temuan & Rekomendasi (<?= count($seoIssues) ?>)</h3>
                <?php if (!$seoIssues): ?><p class="mt-3 text-xs text-emerald-600">✓ Tidak ada temuan.</p><?php else: ?>
                    <ul class="mt-3 space-y-3">
                        <?php foreach ($seoIssues as $is): ?><li class="rounded-xl border border-slate-100 p-3 text-xs dark:border-slate-800"><div class="font-semibold <?= e($sevClass[$is['severity']] ?? '') ?>"><?= e(strtoupper((string) $is['severity'])) ?> · <?= e($is['message']) ?></div><div class="mt-1 text-slate-500">→ <?= e($is['recommendation']) ?></div></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>

    <!-- Hygiene panel -->
    <div data-tab-panel="hygiene" data-tab-group="audit" class="hidden">
        <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h3 class="text-sm font-bold">Trafik 404/410 (30 hari terakhir)</h3>
            <p class="mt-1 text-xs text-slate-500">Berasal dari status respons halaman yang dilaporkan snippet saat kunjungan.</p>
            <?php if (!$nf): ?><p class="mt-4 text-xs text-emerald-600">✓ Tidak ada trafik ke halaman 404/410 yang tercatat.</p><?php else: ?>
                <ul class="mt-3 divide-y divide-slate-100 text-xs dark:divide-slate-800">
                    <?php foreach ($nf as $n): ?><li class="flex justify-between py-2.5"><span class="font-semibold">HTTP <?= e($n['http_status']) ?></span><span><?= number_format((int) $n['hits']) ?> kunjungan</span></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <!-- Riwayat -->
    <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h3 class="text-sm font-bold">Riwayat Security</h3>
            <div class="mt-3 overflow-x-auto text-xs">
                <table class="w-full text-left"><tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php foreach ($secHist as $r): ?><tr><td class="py-2 pr-3 text-slate-500"><?= e($r['checked_at']) ?></td><td class="py-2 pr-3 font-semibold"><?= e($r['domain']) ?></td><td class="py-2 font-bold"><?= e($r['grade']) ?> · <?= (int) $r['score'] ?></td></tr><?php endforeach; ?>
                    <?php if (!$secHist): ?><tr><td class="py-3 text-slate-400">Belum ada riwayat</td></tr><?php endif; ?>
                </tbody></table>
            </div>
        </section>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h3 class="text-sm font-bold">Riwayat SEO</h3>
            <div class="mt-3 overflow-x-auto text-xs">
                <table class="w-full text-left"><tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php foreach ($seoHist as $r): ?><tr><td class="py-2 pr-3 text-slate-500"><?= e($r['checked_at']) ?></td><td class="py-2 pr-3 font-semibold"><?= e($r['domain']) ?></td><td class="py-2">HTTP <?= e($r['status_code'] ?: '—') ?> · <?= count(json_decode((string) $r['issues_json'], true) ?: []) ?> isu</td></tr><?php endforeach; ?>
                    <?php if (!$seoHist): ?><tr><td class="py-3 text-slate-400">Belum ada riwayat</td></tr><?php endif; ?>
                </tbody></table>
            </div>
        </section>
    </div>
    <?php endif; ?>
</div>

