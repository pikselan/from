-- ============================================================================
-- From — Privacy-First Web Analytics SaaS Multi-Tenant
-- Skema Database Terpadu untuk MariaDB 10.11 / MySQL 8.0+
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET foreign_key_checks = 0;

-- ----------------------------------------------------------------------------
-- 1. USERS
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(120) NOT NULL,
    `email` VARCHAR(191) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `plan_code` ENUM('free', 'starter', 'premium') NOT NULL DEFAULT 'free',
    `status` ENUM('active', 'suspended', 'pending') NOT NULL DEFAULT 'active',
    `digest_frequency` ENUM('none', 'daily', 'weekly') NOT NULL DEFAULT 'weekly',
    `webhook_url_enc` TEXT NULL COMMENT 'Encrypted via AES-256-GCM',
    `webhook_secret_enc` TEXT NULL COMMENT 'Encrypted via AES-256-GCM',
    `self_excluded` TINYINT(1) NOT NULL DEFAULT 0,
    `is_admin` TINYINT(1) NOT NULL DEFAULT 0,
    `email_verified_at` DATETIME NULL,
    `totp_secret` VARCHAR(191) NULL,
    `totp_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `session_epoch` INT NOT NULL DEFAULT 0,
    `trial_used_at` DATETIME NULL COMMENT 'Set when the account started its one-time paid-plan trial',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_email` (`email`),
    KEY `idx_users_plan_status` (`plan_code`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. SITES (Domains)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sites` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(120) NOT NULL DEFAULT '',
    `site_key` CHAR(16) NOT NULL,
    `domain` VARCHAR(191) NOT NULL,
    `timezone` VARCHAR(64) NOT NULL DEFAULT 'Asia/Jakarta',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_locked` TINYINT(1) NOT NULL DEFAULT 0,
    `archive_reason` VARCHAR(191) NULL,
    `uptime_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `uptime_url` VARCHAR(255) NULL,
    `uptime_fail_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `custom_collector_domain` VARCHAR(191) NULL,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sites_site_key` (`site_key`),
    KEY `idx_sites_user_active` (`user_id`, `is_active`, `is_locked`),
    KEY `idx_sites_domain` (`domain`),
    CONSTRAINT `fk_sites_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. SUBSCRIPTIONS & USAGE_MONTHLY
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `subscriptions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `plan_code` ENUM('free', 'starter', 'premium') NOT NULL DEFAULT 'free',
    `status` ENUM('trial', 'active', 'past_due', 'expired') NOT NULL DEFAULT 'active',
    `amount_idr` INT UNSIGNED NOT NULL DEFAULT 0,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `current_period_start` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `current_period_end` DATETIME NOT NULL,
    `grace_until` DATETIME NULL,
    `cancel_at_period_end` TINYINT(1) NOT NULL DEFAULT 0,
    `downgrade_pending_selection` TINYINT(1) NOT NULL DEFAULT 0,
    `downgraded_from` ENUM('free', 'starter', 'premium') NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_subscriptions_user` (`user_id`),
    KEY `idx_subscriptions_status_end` (`status`, `current_period_end`),
    CONSTRAINT `fk_subscriptions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `usage_monthly` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `site_id` BIGINT UNSIGNED NULL,
    `period_ym` CHAR(7) NOT NULL COMMENT 'YYYY-MM',
    `pageviews_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `events_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `quota_limit` BIGINT UNSIGNED NOT NULL DEFAULT 10000,
    `grace_started_at` DATETIME NULL,
    `grace_ends_at` DATETIME NULL,
    `status` ENUM('ok', 'warning_80', 'grace', 'paused') NOT NULL DEFAULT 'ok',
    `notified_80` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_usage_tenant_period` (`user_id`, `period_ym`),
    KEY `idx_usage_site_period` (`site_id`, `period_ym`),
    KEY `idx_usage_status_period` (`period_ym`, `status`),
    CONSTRAINT `fk_usage_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_usage_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. PAYMENT_LOGS
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `payment_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `amount` INT UNSIGNED NOT NULL DEFAULT 0,
    `plan_code` ENUM('free', 'starter', 'premium') NOT NULL,
    `payment_method` VARCHAR(64) NOT NULL DEFAULT 'manual_transfer',
    `reference_id` VARCHAR(100) NOT NULL,
    `status` ENUM('pending', 'paid', 'failed', 'expired', 'refunded') NOT NULL DEFAULT 'pending',
    `notes` VARCHAR(255) NULL,
    `payload_json` JSON NULL,
    `verified_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_payment_reference_id` (`reference_id`),
    KEY `idx_payment_user_created` (`user_id`, `created_at`),
    KEY `idx_payment_status` (`status`, `created_at`),
    CONSTRAINT `fk_payment_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. AUDIT_LOGS (Security trail; IP disamarkan/masked)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NULL,
    `action` VARCHAR(80) NOT NULL,
    `ip_address` VARCHAR(64) NOT NULL DEFAULT 'masked',
    `meta_json` JSON NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_user_created` (`user_id`, `created_at`),
    KEY `idx_audit_action_created` (`action`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. RAW_EVENTS (Retensi pendek 7-30 hari; TIDAK menyimpan IP mentah)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `raw_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `site_id` BIGINT UNSIGNED NOT NULL,
    `visitor_hash` CHAR(64) NOT NULL COMMENT 'SHA256(IP+UA+site_id+YYYY-MM-DD+server_salt)',
    `session_id` VARCHAR(64) NOT NULL,
    `event_type` ENUM('pageview', 'heartbeat', 'custom', '404') NOT NULL DEFAULT 'pageview',
    `event_name` VARCHAR(100) NULL,
    `path` VARCHAR(255) NOT NULL DEFAULT '/',
    `referrer_domain` VARCHAR(191) NOT NULL DEFAULT 'Direct',
    `country_code` CHAR(2) NOT NULL DEFAULT 'XX',
    `city` VARCHAR(100) NOT NULL DEFAULT 'Unknown',
    `device_type` ENUM('desktop', 'mobile', 'tablet') NOT NULL DEFAULT 'desktop',
    `browser` VARCHAR(64) NOT NULL DEFAULT 'Other',
    `os` VARCHAR(64) NOT NULL DEFAULT 'Other',
    `search_engine` VARCHAR(32) NULL,
    `search_query` VARCHAR(191) NULL,
    `utm_source` VARCHAR(120) NULL,
    `utm_medium` VARCHAR(120) NULL,
    `utm_campaign` VARCHAR(120) NULL,
    `duration_sec` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_raw_site_created` (`site_id`, `created_at`),
    KEY `idx_raw_site_session` (`site_id`, `session_id`),
    KEY `idx_raw_site_type_created` (`site_id`, `event_type`, `created_at`),
    KEY `idx_raw_created_at` (`created_at`),
    CONSTRAINT `fk_raw_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. DAILY_SITE_STATS (Roll-up harian metrik inti)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `daily_site_stats` (
    `site_id` BIGINT UNSIGNED NOT NULL,
    `stat_date` DATE NOT NULL,
    `pageviews` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `unique_visitors` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `sessions` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `bounces` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `total_duration_sec` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`site_id`, `stat_date`),
    KEY `idx_daily_stats_date` (`stat_date`),
    CONSTRAINT `fk_daily_stats_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. DAILY_DIMENSION_STATS (Roll-up harian per dimensi)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `daily_dimension_stats` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `site_id` BIGINT UNSIGNED NOT NULL,
    `stat_date` DATE NOT NULL,
    `dim_type` ENUM('page', 'referrer', 'country', 'city', 'device', 'browser', 'os', 'utm_source', 'utm_medium', 'utm_campaign', 'event', '404_path') NOT NULL,
    `dim_value` VARCHAR(255) NOT NULL,
    `hits` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `unique_visitors` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_daily_dim` (`site_id`, `stat_date`, `dim_type`, `dim_value`(191)),
    KEY `idx_dim_site_type_date` (`site_id`, `dim_type`, `stat_date`),
    CONSTRAINT `fk_daily_dim_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. UPTIME_CHECKS & UPTIME_INCIDENTS
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `uptime_checks` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `site_id` BIGINT UNSIGNED NOT NULL,
    `status` ENUM('up', 'down', 'degraded') NOT NULL,
    `http_code` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
    `error_message` VARCHAR(255) NULL,
    `checked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_uptime_site_checked` (`site_id`, `checked_at`),
    CONSTRAINT `fk_uptime_checks_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `uptime_incidents` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `site_id` BIGINT UNSIGNED NOT NULL,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `resolved_at` DATETIME NULL,
    `last_notified_at` DATETIME NULL,
    `reason` VARCHAR(255) NOT NULL,
    `consecutive_failures` INT UNSIGNED NOT NULL DEFAULT 1,
    `is_open` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_incidents_site_open` (`site_id`, `is_open`, `started_at`),
    CONSTRAINT `fk_incidents_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. SECURITY_AUDITS
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_audits` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `site_id` BIGINT UNSIGNED NOT NULL,
    `score` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `grade` CHAR(1) NOT NULL DEFAULT 'F',
    `https_redirect` TINYINT(1) NOT NULL DEFAULT 0,
    `ssl_expires_at` DATETIME NULL,
    `headers_json` JSON NULL,
    `recommendations_json` JSON NULL,
    `error_message` VARCHAR(255) NULL,
    `checked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_security_site_checked` (`site_id`, `checked_at`),
    CONSTRAINT `fk_security_audits_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. SEO_AUDITS
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `seo_audits` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `site_id` BIGINT UNSIGNED NOT NULL,
    `target_url` VARCHAR(255) NOT NULL,
    `status_code` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `title_len` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `meta_desc_len` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `h1_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `has_canonical` TINYINT(1) NOT NULL DEFAULT 0,
    `robots_txt_ok` TINYINT(1) NOT NULL DEFAULT 0,
    `sitemap_ok` TINYINT(1) NOT NULL DEFAULT 0,
    `score` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `issues_json` JSON NULL,
    `meta_json` JSON NULL,
    `checked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_seo_site_checked` (`site_id`, `checked_at`),
    CONSTRAINT `fk_seo_audits_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. SUPPORTING SAAS TABLES (Auth reset, Share links, API keys, Teams, Rate limit, Notifications, Cron state)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `password_resets` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pw_reset_token` (`token_hash`),
    KEY `idx_pw_reset_user` (`user_id`, `expires_at`),
    CONSTRAINT `fk_pw_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `share_links` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `site_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `token` CHAR(40) NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `watermark_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `views_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `last_viewed_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_share_token` (`token`),
    KEY `idx_share_user_site` (`user_id`, `site_id`),
    CONSTRAINT `fk_share_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_share_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_keys` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(80) NOT NULL DEFAULT 'Read-Only API Key',
    `key_prefix` VARCHAR(16) NOT NULL,
    `key_hash` CHAR(64) NOT NULL,
    `last_used_at` DATETIME NULL,
    `revoked_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_api_key_hash` (`key_hash`),
    KEY `idx_api_key_user` (`user_id`, `revoked_at`),
    CONSTRAINT `fk_api_key_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `team_members` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `owner_user_id` BIGINT UNSIGNED NOT NULL,
    `member_user_id` BIGINT UNSIGNED NULL,
    `invited_email` VARCHAR(191) NOT NULL,
    `role` ENUM('admin', 'viewer') NOT NULL DEFAULT 'viewer',
    `status` ENUM('pending', 'active', 'revoked') NOT NULL DEFAULT 'pending',
    `invite_token_hash` CHAR(64) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_team_owner_email` (`owner_user_id`, `invited_email`),
    KEY `idx_team_member_user` (`member_user_id`, `status`),
    CONSTRAINT `fk_team_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limits` (
    `bucket_key` VARCHAR(191) NOT NULL,
    `window_start` BIGINT UNSIGNED NOT NULL,
    `hits` INT UNSIGNED NOT NULL DEFAULT 1,
    `expires_at` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`bucket_key`, `window_start`),
    KEY `idx_rate_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `site_id` BIGINT UNSIGNED NULL,
    `type` VARCHAR(50) NOT NULL,
    `severity` ENUM('info', 'warning', 'critical') NOT NULL DEFAULT 'info',
    `title` VARCHAR(160) NOT NULL,
    `message` TEXT NOT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_notif_user_read` (`user_id`, `is_read`, `created_at`),
    CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_notif_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cron_state` (
    `task_name` VARCHAR(50) NOT NULL,
    `last_run_at` DATETIME NULL,
    `last_status` VARCHAR(30) NOT NULL DEFAULT 'never',
    `last_meta_json` JSON NULL,
    PRIMARY KEY (`task_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 21. BOT_HITS (kunjungan robot/crawler dicatat terpisah agar tidak mencemari metrik)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `bot_hits` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `site_id` BIGINT UNSIGNED NOT NULL,
    `bot_name` VARCHAR(64) NOT NULL DEFAULT 'Unknown bot',
    `path` VARCHAR(191) NOT NULL DEFAULT '/',
    `country_code` CHAR(2) NOT NULL DEFAULT 'XX',
    `user_agent_family` VARCHAR(64) NOT NULL DEFAULT 'Other',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_bot_hits_site_created` (`site_id`, `created_at`),
    KEY `idx_bot_hits_site_name` (`site_id`, `bot_name`),
    CONSTRAINT `fk_bot_hits_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 22. APP_SETTINGS (konfigurasi aplikasi yang dapat diubah dari antarmuka /admin/settings)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `app_settings` (
    `setting_key` VARCHAR(96) NOT NULL,
    `setting_value` TEXT NULL,
    `is_secret` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_by` BIGINT UNSIGNED NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`),
    CONSTRAINT `fk_app_settings_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET foreign_key_checks = 1;

CREATE TABLE IF NOT EXISTS `email_outbox` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `to_email` VARCHAR(191) NOT NULL,
  `subject` VARCHAR(255) NOT NULL,
  `body` MEDIUMTEXT NOT NULL,
  `transport` VARCHAR(16) NOT NULL DEFAULT 'log',
  `status` VARCHAR(16) NOT NULL DEFAULT 'queued',
  `attempts` INT NOT NULL DEFAULT 0,
  `last_error` TEXT NULL,
  `sent_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_outbox_status` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_verifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_email_verif_token` (`token_hash`),
  KEY `idx_email_verif_user` (`user_id`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `alert_rules` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `rule_type` VARCHAR(32) NOT NULL,
  `threshold` DECIMAL(10,2) NOT NULL DEFAULT 0,
  `window_minutes` INT NOT NULL DEFAULT 60,
  `channel` VARCHAR(16) NOT NULL DEFAULT 'email',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_triggered_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_alert_rules_site` (`site_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `annotations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `label` VARCHAR(160) NOT NULL,
  `category` VARCHAR(24) NOT NULL DEFAULT 'note',
  `happened_on` DATE NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_annotations_site` (`site_id`, `happened_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `goals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `match_type` VARCHAR(16) NOT NULL DEFAULT 'path',
  `match_value` VARCHAR(191) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_goals_site` (`site_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `web_vitals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id` BIGINT UNSIGNED NOT NULL,
  `metric` VARCHAR(16) NOT NULL,
  `value` DECIMAL(10,2) NOT NULL,
  `rating` VARCHAR(16) NOT NULL DEFAULT 'unknown',
  `path` VARCHAR(191) NULL,
  `device_type` VARCHAR(16) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_vitals_site` (`site_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
