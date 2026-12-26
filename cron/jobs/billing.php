<?php
/** From cron job: siklus billing, kedaluwarsa & downgrade rule. */
declare(strict_types=1);

use From\Database;
use From\Billing;

$expired = Billing::expireOverdue();
Database::q('DELETE FROM rate_limits WHERE window_start < ?', [time() - 7200]);
Database::q('DELETE FROM sessions WHERE expires_at < ?', [Database::now()]);
Database::q('DELETE FROM password_resets WHERE expires_at < ? OR used_at IS NOT NULL', [Database::now()]);
return "billing: {$expired} langganan kedaluwarsa, cleanup rate_limits/sessions/token";
