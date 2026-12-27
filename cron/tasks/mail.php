<?php

declare(strict_types=1);

/**
 * Cron Task: flush antrean email (email_outbox) via transport yang dikonfigurasi admin.
 */

use From\Services\MailService;

return static function (array $options = []): array {
    $result = MailService::flush(50);
    return [
        'sent' => $result['sent'],
        'failed' => $result['failed'],
        'transport' => MailService::transport(),
    ];
};
