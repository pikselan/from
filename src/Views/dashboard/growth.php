<?php

declare(strict_types=1);

use From\Core\Security;
use From\Services\AlertRuleService;
use From\Services\GrowthService;

/** @var array<string, mixed>|null $activeSite */
/** @var list<array<string, mixed>> $sites */
/** @var list<array<string, mixed>> $annotations */
/** @var list<array<string, mixed>> $goals */
/** @var array<string, mixed> $funnel */
/** @var list<array<string, mixed>> $alertRules */
/** @var string $notice @var string $error */
$csrf = Security::csrfToken();
$num = static fn(int|float $n): string => number_format((float) $n, 0, ',', '.');

$messages = [
    'annotation_added' => t('Annotation added.'),
    'annotation_deleted' => t('Annotation deleted.'),
    'goal_added' => t('Goal added.'),
    'goal_deleted' => t('Goal deleted.'),
    'rule_added' => t('Alert rule created.'),
    'rule_deleted' => t('Alert rule deleted.'),
    'annotation_error' => t('Could not save the annotation — check the label.'),
    'goal_error' => t('Could not save the goal — check the name/value.'),
    'rule_error' => t('Could not create the alert rule.'),
    'unknown' => t('Unknown action.'),
];
$errors = [
    'csrf' => t('Invalid CSRF token. Reload the page and try again.'),
    'forbidden' => t('Your role cannot change this data.'),
];
?>
<div class="mb-4 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h1 class="text-lg font-bold text-slate-900 dark:text-white"><?= t('Growth, annotations & alerts') ?></h1>
        <p class="text-[11px] text-slate-500 dark:text-slate-400">
            <?= t('Active domain:') ?> <?= Security::e((string) ($activeSite['domain'] ?? t('no domain yet'))) ?> ·
            <?= t('conversion funnel computed from the last 30 days of visits') ?>
        </p>
    </div>
</div>

<?php if (isset($messages[$notice])): ?>
    <div class="mb-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-300"><?= Security::e($messages[$notice]) ?></div>
<?php endif; ?>
<?php if (isset($errors[$error])): ?>
    <div class="mb-3 rounded-lg border border-rose-200 bg-rose-50 px-4 py-2.5 text-xs text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/50 dark:text-rose-300"><?= Security::e($errors[$error]) ?></div>
<?php endif; ?>

<div class="grid grid-cols-1 gap-3 lg:grid-cols-2 xl:grid-cols-3">

    <section class="from-card p-4 xl:col-span-2">
        <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= t('Conversion funnel (30 days)') ?></h2>
        <p class="mt-0.5 text-[10px] text-slate-400"><?= $num((int) ($funnel['visitors'] ?? 0)) ?> <?= t('unique visitors in this period') ?></p>

        <?php if ($goals === []): ?>
            <p class="mt-3 text-xs text-slate-400"><?= t('No goals yet. Add a goal in the panel to see the funnel.') ?></p>
        <?php else: ?>
            <ul class="mt-3 space-y-3">
                <?php foreach ($funnel['goals'] as $row): ?>
                    <li>
                        <div class="flex items-center justify-between text-xs">
                            <span class="truncate text-slate-700 dark:text-slate-200"><?= Security::e((string) $row['name']) ?>
                                <span class="ml-1 font-mono text-[10px] text-slate-400"><?= Security::e((string) $row['match_value']) ?></span>
                            </span>
                            <span class="ml-2 shrink-0 tabular-nums text-slate-500 dark:text-slate-400"><?= $num((int) $row['visitors']) ?> · <?= number_format((float) $row['rate'], 1, ',', '.') ?>%</span>
                        </div>
                        <div class="mt-1 h-2 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-emerald-500" style="width:<?= number_format(min(100, (float) $row['rate']), 1, '.', '') ?>%"></div>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <form method="post" action="/app/growth" class="mt-4 grid grid-cols-1 gap-2 border-t border-slate-100 pt-3 dark:border-slate-800 sm:grid-cols-4">
            <input type="hidden" name="_csrf" value="<?= Security::e($csrf) ?>">
            <input type="hidden" name="action" value="add_goal">
            <input name="name" required maxlength="120" placeholder="<?= Security::e(t('Goal name (e.g. Trial signup)')) ?>" class="from-input py-1.5 text-xs sm:col-span-2">
            <select name="match_type" class="from-input py-1.5 text-xs">
                <?php foreach (GrowthService::MATCH_TYPES as $value => $label): ?>
                    <option value="<?= Security::e($value) ?>"><?= Security::e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <input name="match_value" required maxlength="191" placeholder="/terima-kasih" class="from-input py-1.5 text-xs">
            <button type="submit" class="from-btn-primary py-1.5 text-xs sm:col-span-4"><?= t('Add goal') ?></button>
        </form>

        <?php if ($goals !== []): ?>
            <ul class="mt-3 divide-y divide-slate-100 text-xs dark:divide-slate-800">
                <?php foreach ($goals as $goal): ?>
                    <li class="flex items-center justify-between py-1.5">
                        <span class="truncate text-slate-600 dark:text-slate-300">
                            <?= Security::e((string) $goal['name']) ?>
                            <span class="ml-1 font-mono text-[10px] text-slate-400"><?= Security::e((string) $goal['match_type']) ?>:<?= Security::e((string) $goal['match_value']) ?></span>
                        </span>
                        <form method="post" action="/app/growth" class="inline">
                            <input type="hidden" name="_csrf" value="<?= Security::e($csrf) ?>">
                            <input type="hidden" name="action" value="delete_goal">
                            <input type="hidden" name="id" value="<?= (int) $goal['id'] ?>">
                            <button type="submit" class="text-[11px] text-rose-600 hover:underline dark:text-rose-400">Hapus</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="from-card p-4">
        <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= t('Annotations') ?></h2>
        <p class="mt-0.5 text-[10px] text-slate-400"><?= t('Mark deploys, campaigns, or incidents') ?></p>

        <form method="post" action="/app/growth" class="mt-3 space-y-2">
            <input type="hidden" name="_csrf" value="<?= Security::e($csrf) ?>">
            <input type="hidden" name="action" value="add_annotation">
            <input name="label" required maxlength="160" placeholder="mis. Deploy v1.4 — cache baru" class="from-input py-1.5 text-xs">
            <div class="flex gap-2">
                <select name="category" class="from-input py-1.5 text-xs">
                    <?php foreach (GrowthService::CATEGORIES as $category): ?>
                        <option value="<?= Security::e($category) ?>"><?= Security::e(ucfirst($category)) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="date" name="happened_on" value="<?= Security::e(gmdate('Y-m-d')) ?>" class="from-input py-1.5 text-xs">
            </div>
            <button type="submit" class="from-btn-primary w-full py-1.5 text-xs"><?= t('Save annotation') ?></button>
        </form>

        <ul class="mt-3 max-h-56 space-y-2 overflow-y-auto text-xs">
            <?php if ($annotations === []): ?>
                <li class="text-slate-400"><?= t('No annotations yet.') ?></li>
            <?php endif; ?>
            <?php foreach ($annotations as $annotation): ?>
                <li class="flex items-start justify-between gap-2 rounded-lg bg-slate-50 px-2.5 py-2 dark:bg-slate-800/50">
                    <div class="min-w-0">
                        <p class="truncate text-slate-700 dark:text-slate-200"><?= Security::e((string) $annotation['label']) ?></p>
                        <p class="text-[10px] uppercase tracking-wide text-slate-400"><?= Security::e((string) $annotation['category']) ?> · <?= Security::e((string) $annotation['happened_on']) ?></p>
                    </div>
                    <form method="post" action="/app/growth" class="shrink-0">
                        <input type="hidden" name="_csrf" value="<?= Security::e($csrf) ?>">
                        <input type="hidden" name="action" value="delete_annotation">
                        <input type="hidden" name="id" value="<?= (int) $annotation['id'] ?>">
                        <button type="submit" class="text-[10px] text-rose-600 hover:underline dark:text-rose-400">Hapus</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="from-card p-4 lg:col-span-2 xl:col-span-3">
        <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400"><?= t('Custom alert rules') ?></h2>
        <p class="mt-0.5 text-[10px] text-slate-400"><?= t('Evaluated by cron every 5 minutes · 15-minute cooldown per rule') ?></p>

        <form method="post" action="/app/growth" class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-6">
            <input type="hidden" name="_csrf" value="<?= Security::e($csrf) ?>">
            <input type="hidden" name="action" value="add_alert_rule">
            <select name="site_id" class="from-input py-1.5 text-xs sm:col-span-2">
                <?php foreach ($sites as $site): ?>
                    <option value="<?= (int) $site['id'] ?>" <?= (int) ($activeSite['id'] ?? 0) === (int) $site['id'] ? 'selected' : '' ?>><?= Security::e((string) $site['domain']) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="rule_type" class="from-input py-1.5 text-xs">
                <?php foreach (AlertRuleService::TYPES as $type => $label): ?>
                    <option value="<?= Security::e($type) ?>"><?= Security::e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <input name="threshold" type="number" step="0.1" min="0.1" value="30" class="from-input py-1.5 text-xs" aria-label="<?= Security::e(t('Threshold')) ?>">
            <select name="window_minutes" class="from-input py-1.5 text-xs">
                <option value="30"><?= t('30 minutes') ?></option>
                <option value="60" selected><?= t('60 minutes') ?></option>
                <option value="180"><?= t('3 hours') ?></option>
                <option value="1440"><?= t('24 hours') ?></option>
            </select>
            <select name="channel" class="from-input py-1.5 text-xs">
                <option value="both">Email + in-app</option>
                <option value="email">Email</option>
                <option value="inapp">In-app</option>
            </select>
            <button type="submit" class="from-btn-primary py-1.5 text-xs sm:col-span-6"><?= t('Add rule') ?></button>
        </form>

        <div class="mt-3 overflow-x-auto">
            <div class="-mx-1 overflow-x-auto pb-1">
                <table class="w-full min-w-[26rem] text-left text-xs">
                <thead class="text-[10px] uppercase tracking-wider text-slate-400">
                    <tr>
                        <th class="py-1.5 pr-3"><?= t('Domain') ?></th>
                        <th class="py-1.5 pr-3"><?= t('Type') ?></th>
                        <th class="py-1.5 pr-3"><?= t('Threshold') ?></th>
                        <th class="py-1.5 pr-3"><?= t('Window') ?></th>
                        <th class="py-1.5 pr-3"><?= t('Channel') ?></th>
                        <th class="py-1.5 pr-3"><?= t('Last') ?></th>
                        <th class="py-1.5"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php if ($alertRules === []): ?>
                        <tr><td colspan="7" class="py-3 text-center text-slate-400"><?= t('No alert rules yet.') ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($alertRules as $rule): ?>
                        <tr>
                            <td class="py-1.5 pr-3 text-slate-600 dark:text-slate-300"><?= Security::e((string) ($rule['site_domain'] ?? '-')) ?></td>
                            <td class="py-1.5 pr-3"><?= Security::e(AlertRuleService::TYPES[(string) $rule['rule_type']] ?? (string) $rule['rule_type']) ?></td>
                            <td class="py-1.5 pr-3 tabular-nums"><?= Security::e(rtrim(rtrim(number_format((float) $rule['threshold'], 2, '.', ''), '0'), '.')) ?></td>
                            <td class="py-1.5 pr-3 tabular-nums"><?= (int) $rule['window_minutes'] ?> m</td>
                            <td class="py-1.5 pr-3"><?= Security::e((string) $rule['channel']) ?></td>
                            <td class="py-1.5 pr-3 text-slate-400"><?= Security::e((string) ($rule['last_triggered_at'] ?? '—')) ?></td>
                            <td class="py-1.5 text-right">
                                <form method="post" action="/app/growth" class="inline">
                                    <input type="hidden" name="_csrf" value="<?= Security::e($csrf) ?>">
                                    <input type="hidden" name="action" value="delete_alert_rule">
                                    <input type="hidden" name="id" value="<?= (int) $rule['id'] ?>">
                                    <button type="submit" class="text-[11px] text-rose-600 hover:underline dark:text-rose-400">Hapus</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    </section>
</div>
