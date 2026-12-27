<?php

declare(strict_types=1);

/**
 * Cron Task: evaluasi aturan alert kustom milik tenant (traffic drop/spike, 404, kuota).
 */

use From\Services\AlertRuleService;
use From\Services\SettingsService;

return static function (array $options = []): array {
    if ((string) SettingsService::get('ops.alert_rules_enabled', '1') !== '1') {
        return ['skipped' => 'alert_rules_disabled'];
    }
    return AlertRuleService::evaluate();
};
