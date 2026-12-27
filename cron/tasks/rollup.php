<?php

declare(strict_types=1);

/**
 * Cron Task: Rollup raw_events -> daily_site_stats & daily_dimension_stats (Invariant #2).
 */

use From\Services\RollupService;

return static function (array $options = []): array {
    $lookbackDays = isset($options['lookback_days']) ? max(1, min(30, (int) $options['lookback_days'])) : 2;
    $res = RollupService::rollupAllSites($lookbackDays);
    return [
        'module' => 'rollup',
        'sites' => $res['sites'],
        'rolled_buckets' => $res['dates'],
    ];
};
