<?php

declare(strict_types=1);

use From\Core\I18n;
use From\Core\Security;

/**
 * Pemilih bahasa ringkas (EN/ID) untuk halaman publik, auth, share, dan demo.
 *
 * @var string $variant 'pill' (default) atau 'bare'
 */
$variant = $variant ?? 'pill';
$wrapperClass = $variant === 'bare'
    ? 'inline-flex overflow-hidden rounded-md border border-slate-200 text-[11px] font-semibold dark:border-slate-700'
    : 'inline-flex overflow-hidden rounded-lg border border-slate-200 bg-white text-[11px] font-semibold shadow-sm dark:border-slate-700 dark:bg-slate-900';
?>
<div class="<?= $wrapperClass ?>" role="group" aria-label="<?= Security::e(t('Language')) ?>">
    <?php foreach (I18n::SUPPORTED as $locale): ?>
        <a href="<?= Security::e(I18n::switchUrl($locale)) ?>"
           lang="<?= Security::e($locale) ?>"
           hreflang="<?= Security::e($locale) ?>"
           title="<?= Security::e(I18n::label($locale)) ?>"
           class="px-2.5 py-1.5 transition <?= I18n::is($locale) ? 'bg-emerald-600 text-white dark:bg-emerald-500 dark:text-slate-950' : 'text-slate-600 hover:bg-slate-50 dark:text-slate-300 dark:hover:bg-slate-800' ?>"><?= Security::e(I18n::shortLabel($locale)) ?></a>
    <?php endforeach; ?>
</div>
