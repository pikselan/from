<?php

declare(strict_types=1);

/**
 * Cron Task: Retention Pruning (raw_events & rollups per plan), Cache/RateLimit cleanup,
 * and Expired Subscription / Grace Period enforcement.
 */

use From\Services\RollupService;
use From\Services\SubscriptionService;

return static function (array $options = []): array {
    $pruneData = RollupService::pruneOldData();
    $pruneRuntime = RollupService::pruneRuntimeArtifacts();
    $subChanges = SubscriptionService::processExpiredSubscriptions();

    return [
        'module' => 'maintenance',
        'raw_deleted' => $pruneData['raw_deleted'],
        'site_stats_deleted' => $pruneData['site_stats_deleted'],
        'dim_stats_deleted' => $pruneData['dim_stats_deleted'],
        'cache_pruned' => $pruneRuntime['cache_pruned'],
        'rate_limits_pruned' => $pruneRuntime['rate_limits_pruned'],
        'subscription_transitions' => $subChanges,
    ];
};
