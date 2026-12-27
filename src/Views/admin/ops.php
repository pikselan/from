<?php

declare(strict_types=1);

use From\Core\Security;

/** @var array<string, mixed> $health */
/** @var list<array<string, mixed>> $cronState */
/** @var list<array<string, mixed>> $backups */
/** @var array<string, mixed> $mailStats */
/** @var array{type: string, message: string}|null $flash */
?>
<div class="space-y-4">
    <?php if ($flash !== null): ?>
        <div class="rounded-xl border px-4 py-3 text-sm <?= $flash['type'] === 'ok'
            ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-300'
            : 'border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-300' ?>"><?= Security::e($flash['message']) ?></div>
    <?php endif; ?>

    <div class="from-card p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">Installation health</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">Checked <?= Security::e((string) $health['generated_at']) ?> UTC · public endpoint <code>/healthz</code></p>
            </div>
            <span class="rounded-full px-3 py-1 text-xs font-semibold <?= $health['ok']
                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300'
                : 'bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300' ?>">
                <?= $health['ok'] ? 'SEHAT' : 'PERLU PERHATIAN' ?>
            </span>
        </div>
        <ul class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
            <?php foreach ($health['checks'] as $check): ?>
                <li class="rounded-lg border px-3 py-2 text-xs <?= $check['ok']
                    ? 'border-slate-200 dark:border-slate-800'
                    : 'border-rose-200 bg-rose-50 dark:border-rose-900/60 dark:bg-rose-950/30' ?>">
                    <div class="flex items-center justify-between">
                        <span class="font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= Security::e((string) $check['name']) ?></span>
                        <span class="<?= $check['ok'] ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' ?>"><?= $check['ok'] ? 'OK' : 'GAGAL' ?></span>
                    </div>
                    <p class="mt-0.5 break-words text-slate-600 dark:text-slate-300"><?= Security::e((string) $check['detail']) ?></p>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="from-card p-5">
            <h2 class="text-sm font-bold text-slate-900 dark:text-white">Cron &amp; email queue</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">
                Queued: <?= (int) $mailStats['queued'] ?> · failed: <?= (int) $mailStats['failed'] ?> · sent in 24h: <?= (int) $mailStats['sent_24h'] ?>
            </p>
            <div class="mt-3 overflow-x-auto">
                <div class="-mx-1 overflow-x-auto pb-1">
                    <table class="w-full text-left text-xs min-w-[26rem]">
                    <thead class="text-[10px] uppercase tracking-wider text-slate-400">
                        <tr><th class="py-1.5 pr-3">Module</th><th class="py-1.5 pr-3">Last</th><th class="py-1.5">Status</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <?php if ($cronState === []): ?>
                            <tr><td colspan="3" class="py-3 text-center text-slate-400">Cron has never run.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($cronState as $cron): ?>
                            <tr>
                                <td class="py-1.5 pr-3 font-mono text-[11px]"><?= Security::e((string) $cron['task_name']) ?></td>
                                <td class="py-1.5 pr-3 text-slate-500 dark:text-slate-400"><?= Security::e((string) ($cron['last_run_at'] ?? '—')) ?></td>
                                <td class="py-1.5"><?= Security::e((string) $cron['last_status']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
            <p class="mt-2 text-[11px] text-slate-400">
                Jalankan: <code>php cron/run.php --module=mail</code> · <code>--module=alerts</code> · <code>--module=ops</code>
            </p>
        </div>

        <div class="from-card p-5">
            <h2 class="text-sm font-bold text-slate-900 dark:text-white">Backup &amp; retention</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">Latest files in the backup folder (trimmed automatically by <code>scripts/backup.php</code>)</p>
            <ul class="mt-3 space-y-1.5 text-xs">
                <?php if ($backups === []): ?>
                    <li class="text-slate-400">No backup files yet.</li>
                <?php endif; ?>
                <?php foreach ($backups as $backup): ?>
                    <li class="flex items-center justify-between gap-2 rounded-lg bg-slate-50 px-2.5 py-1.5 dark:bg-slate-800/50">
                        <span class="truncate font-mono text-[11px] text-slate-600 dark:text-slate-300"><?= Security::e((string) $backup['name']) ?></span>
                        <span class="shrink-0 text-[10px] text-slate-400"><?= Security::e((string) $backup['size_human']) ?> · <?= Security::e((string) $backup['modified_at']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>

            <form method="post" action="/admin/ops/purge" class="mt-4 border-t border-slate-100 pt-3 dark:border-slate-800"
                  onsubmit="return confirm('Hapus data mentah (raw_events & web vitals) yang melewati retensi? Tindakan ini tidak bisa dibatalkan.');">
                <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">
                <p class="text-[11px] text-slate-500 dark:text-slate-400">Purge raw data older than the retention window (<?= (int) \From\Services\SettingsService::get('ops.raw_events_retention_days', '90') ?> days).</p>
                <button type="submit" class="from-btn-secondary mt-2 py-1.5 text-xs">Run retention cleanup</button>
            </form>
        </div>
    </div>
</div>
