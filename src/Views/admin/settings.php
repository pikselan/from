<?php

declare(strict_types=1);

use From\Core\Config;
use From\Core\Security;

/** @var array<string, array<string, array<string, mixed>>> $groups */
/** @var array<string, string> $values */
/** @var list<string> $savedSecrets */
/** @var array{type: string, message: string}|null $flash */
/** @var string $csrfToken */

$groupMeta = [
    'branding' => ['Branding & identity', 'Application name, base URL, and support contact.'],
    'payment' => ['Payments', 'Gateway, bank transfer account, QRIS, and verification rules.'],
    'billing' => ['Billing & plans', 'How tenants may switch plans and start a trial.'],
    'analytics' => ['Analytics & tracking', 'Collector behaviour and report display.'],
    'notifications' => ['Notifications & email', 'Sender email, digests, and alert webhooks.'],
    'security' => ['Security', 'Admin panel access restrictions and session cookie policy.'],
];
?>

<?php if ($flash !== null): ?>
    <div class="mb-5 rounded-lg px-4 py-3 text-sm <?= $flash['type'] === 'ok'
        ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300'
        : 'bg-rose-50 text-rose-800 dark:bg-rose-950/40 dark:text-rose-300' ?>">
        <?= Security::e($flash['message']) ?>
    </div>
<?php endif; ?>

<div class="mb-4">
    <h1 class="text-lg font-bold text-slate-900 dark:text-white"><?= t('Application configuration') ?></h1>
    <p class="text-xs text-slate-500 dark:text-slate-400">
        <?= t('Values here override') ?> <code>.env</code> / <code>config/config.php</code>.
        <?= t('Secrets are stored encrypted with AES-256-GCM and never shown again.') ?>
    </p>
</div>

<form method="post" action="/admin/settings" class="space-y-4">
    <input type="hidden" name="_csrf" value="<?= Security::e($csrfToken) ?>">

    <?php foreach ($groups as $groupKey => $fields): ?>
        <?php $meta = $groupMeta[$groupKey] ?? [ucfirst($groupKey), '']; ?>
        <section class="from-card p-4">
            <header class="mb-3">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white"><?= Security::e(t($meta[0])) ?></h2>
                <p class="text-[11px] text-slate-500 dark:text-slate-400"><?= Security::e(t($meta[1])) ?></p>
            </header>
            <div class="grid gap-3 sm:grid-cols-2">
                <?php foreach ($fields as $key => $field): ?>
                    <?php
                    $id = 'set-' . str_replace('.', '-', $key);
                    $value = (string) ($values[$key] ?? '');
                    $isSecret = (bool) $field['secret'];
                    $hasSecret = $isSecret && in_array($key, $savedSecrets, true);
                    ?>
                    <div class="<?= in_array($field['type'], ['textarea'], true) ? 'sm:col-span-2' : '' ?>">
                        <label for="<?= Security::e($id) ?>" class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">
                            <?= Security::e(t((string) $field['label'])) ?>
                            <?php if ($hasSecret): ?>
                                <span class="ml-1 rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300"><?= t('stored') ?></span>
                            <?php endif; ?>
                        </label>

                        <?php if ($field['type'] === 'bool'): ?>
                            <input type="hidden" name="s[<?= Security::e($key) ?>]" value="0">
                            <label class="flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300">
                                <input type="checkbox" name="s[<?= Security::e($key) ?>]" value="1" <?= $value === '1' ? 'checked' : '' ?>
                                       class="h-4 w-4 rounded border-slate-300 text-emerald-600">
                                <?= t('On') ?>
                            </label>
                        <?php elseif ($field['type'] === 'select'): ?>
                            <select id="<?= Security::e($id) ?>" name="s[<?= Security::e($key) ?>]" class="from-input py-1.5 text-xs">
                                <?php foreach (($field['options'] ?? []) as $optValue => $optLabel): ?>
                                    <option value="<?= Security::e((string) $optValue) ?>" <?= $value === (string) $optValue ? 'selected' : '' ?>>
                                        <?= Security::e((string) $optLabel) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($field['type'] === 'textarea'): ?>
                            <textarea id="<?= Security::e($id) ?>" name="s[<?= Security::e($key) ?>]" rows="3"
                                      class="from-input w-full text-xs"><?= Security::e($value) ?></textarea>
                        <?php elseif ($isSecret): ?>
                            <input id="<?= Security::e($id) ?>" type="password" name="s[<?= Security::e($key) ?>]" value="" autocomplete="new-password"
                                   placeholder="<?= $hasSecret ? '•••••••• (leave blank to keep)' : 'Not set' ?>"
                                   class="from-input w-full py-1.5 text-xs">
                            <?php if ($hasSecret): ?>
                                <label class="mt-1 flex items-center gap-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                                    <input type="checkbox" name="s[<?= Security::e($key) ?>__clear]" value="1" class="h-3 w-3 rounded border-slate-300">
                                    Hapus nilai tersimpan
                                </label>
                            <?php endif; ?>
                        <?php else: ?>
                            <input id="<?= Security::e($id) ?>"
                                   type="<?= $field['type'] === 'email' ? 'email' : ($field['type'] === 'number' ? 'number' : 'text') ?>"
                                   name="s[<?= Security::e($key) ?>]" value="<?= Security::e($value) ?>"
                                   class="from-input w-full py-1.5 text-xs">
                        <?php endif; ?>

                        <?php if ((string) $field['help'] !== ''): ?>
                            <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400"><?= Security::e((string) $field['help']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>

    <div class="flex items-center gap-2">
        <button type="submit" class="from-btn-primary">Save configuration</button>
        <a href="/admin" class="from-btn-secondary">Cancel</a>
    </div>
</form>

<section class="from-card mt-4 p-4">
    <h2 class="mb-2 text-sm font-semibold text-slate-900 dark:text-white">System information</h2>
    <dl class="grid gap-x-6 gap-y-1.5 text-[11px] sm:grid-cols-2 lg:grid-cols-3">
        <?php
        $info = [
            'PHP' => PHP_VERSION,
            'Driver database' => (string) Config::get('db.driver', 'sqlite'),
            'Zona waktu' => (string) Config::get('app.timezone', 'Asia/Jakarta'),
            'Environment' => (string) Config::get('app.env', 'production'),
            'URL aplikasi efektif' => \From\Services\SettingsService::appUrl(),
            'Seeder demo' => 'php scripts/seed.php --force',
        ];
        foreach ($info as $label => $val): ?>
            <div class="flex justify-between gap-3 border-b border-dashed border-slate-200 pb-1 dark:border-slate-800">
                <dt class="text-slate-500 dark:text-slate-400"><?= Security::e((string) $label) ?></dt>
                <dd class="truncate font-mono text-slate-700 dark:text-slate-300"><?= Security::e((string) $val) ?></dd>
            </div>
        <?php endforeach; ?>
    </dl>
</section>
