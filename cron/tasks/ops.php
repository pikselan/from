<?php

declare(strict_types=1);

/**
 * Cron Task: pembersihan data mentah sesuai retensi + ringkasan kesehatan.
 */

use From\Services\OpsService;

return static function (array $options = []): array {
    $purged = OpsService::purgeOldData();
    $health = OpsService::health();
    return [
        'raw_events_deleted' => $purged['raw_events'],
        'web_vitals_deleted' => $purged['web_vitals'],
        'health_ok' => $health['ok'],
    ];
};
