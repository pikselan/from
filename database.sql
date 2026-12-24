-- =====================================================================
-- From — Skema Database Terpadu
-- Target: MariaDB 10.11 / MySQL 8  (utf8mb4, InnoDB)
-- Idempoten: CREATE TABLE IF NOT EXISTS, aman di-import ulang.
-- Privasi: TIDAK ada penyimpanan IP mentah di tabel analitik.
-- =====================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Pengguna ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name               VARCHAR(120) NOT NULL,
    email              VARCHAR(191) NOT NULL,
    password_hash      VARCHAR(255) NOT NULL,
    plan_code          ENUM('free','starter','premium') NOT NULL DEFAULT 'free',
    status             ENUM('active','suspended') NOT NULL DEFAULT 'active',
    self_exclude       TINYINT(1) NOT NULL DEFAULT 0,
    webhook_url_enc    TEXT NULL,
    digest_frequency   ENUM('none','weekly','daily') NOT NULL DEFAULT 'none',
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_email (email),
    KEY idx_plan (plan_code, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Domain / Site ----------------------------------------------------
CREATE TABLE IF NOT EXISTS sites (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id            BIGINT UNSIGNED NOT NULL,
    site_key           CHAR(16) NOT NULL,
    domain             VARCHAR(191) NOT NULL,
    timezone           VARCHAR(64) NOT NULL DEFAULT 'Asia/Jakarta',
    is_active          TINYINT(1) NOT NULL DEFAULT 1,
    self_exclude_token VARCHAR(64) NULL,
    archived_at        DATETIME NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_site_key (site_key),
    UNIQUE KEY uniq_user_domain (user_id, domain),
    KEY idx_active (is_active, user_id),
    KEY idx_domain (domain)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3a. Langganan -------------------------------------------------------
CREATE TABLE IF NOT EXISTS subscriptions (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id            BIGINT UNSIGNED NOT NULL,
    plan_code          ENUM('free','starter','premium') NOT NULL DEFAULT 'free',
    status             ENUM('trial','active','past_due','expired') NOT NULL DEFAULT 'trial',
    started_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    renewal_at         DATE NULL,
    grace_until        DATETIME NULL,
    last_downgrade_at  DATETIME NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_user (user_id),
    KEY idx_status_renewal (status, renewal_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3b. Pemakaian bulanan & grace period anti-boncos --------------------
CREATE TABLE IF NOT EXISTS usage_monthly (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id            BIGINT UNSIGNED NOT NULL,
    period             CHAR(7) NOT NULL COMMENT 'YYYY-MM (UTC)',
    pageviews          BIGINT UNSIGNED NOT NULL DEFAULT 0,
    custom_events      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    grace_until        DATETIME NULL,
    grace_notified_at  DATETIME NULL,
    paused_at          DATETIME NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_user_period (user_id, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Log pembayaran (idempoten via reference_id) ----------------------
CREATE TABLE IF NOT EXISTS payment_logs (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id            BIGINT UNSIGNED NOT NULL,
    amount             INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Rupiah',
    plan_code          ENUM('free','starter','premium') NOT NULL,
    payment_method     VARCHAR(40) NOT NULL DEFAULT 'manual',
    reference_id       VARCHAR(120) NOT NULL,
    status             ENUM('pending','verified','failed','refunded') NOT NULL DEFAULT 'pending',
    meta_json          TEXT NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_reference (reference_id),
    KEY idx_user_created (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Audit log aksi krusial (ip_address = hash harian, bukan IP mentah)
CREATE TABLE IF NOT EXISTS audit_logs (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id            BIGINT UNSIGNED NULL,
    action             VARCHAR(80) NOT NULL,
    ip_address         CHAR(64) NULL COMMENT 'SHA256(IP + YYYY-MM-DD + salt)',
    meta_json          TEXT NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_user_created (user_id, created_at),
    KEY idx_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Event mentah (retensi pendek 7–30 hari) --------------------------
CREATE TABLE IF NOT EXISTS raw_events (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_id            BIGINT UNSIGNED NOT NULL,
    visitor_hash       CHAR(64) NOT NULL COMMENT 'SHA256(IP+UA+site_id+YYYY-MM-DD+salt)',
    session_id         CHAR(36) NOT NULL,
    event_type         ENUM('pageview','heartbeat','pageleave','custom') NOT NULL DEFAULT 'pageview',
    event_name         VARCHAR(120) NULL,
    path               VARCHAR(512) NOT NULL,
    referrer_domain    VARCHAR(191) NULL,
    country_code       CHAR(2) NULL,
    city               VARCHAR(100) NULL,
    device_type        ENUM('desktop','mobile','tablet') NOT NULL DEFAULT 'desktop',
    browser            VARCHAR(60) NULL,
    os                 VARCHAR(60) NULL,
    utm_source         VARCHAR(100) NULL,
    utm_medium         VARCHAR(100) NULL,
    utm_campaign       VARCHAR(120) NULL,
    http_status        SMALLINT UNSIGNED NULL COMMENT 'Untuk 404/traffic hygiene',
    duration_sec       INT UNSIGNED NOT NULL DEFAULT 0,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_site_created (site_id, created_at),
    KEY idx_site_session (site_id, session_id),
    KEY idx_site_visitor_created (site_id, visitor_hash, created_at),
    KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Roll-up harian per site ------------------------------------------
CREATE TABLE IF NOT EXISTS daily_site_stats (
    site_id            BIGINT UNSIGNED NOT NULL,
    stat_date          DATE NOT NULL,
    pageviews          INT UNSIGNED NOT NULL DEFAULT 0,
    unique_visitors    INT UNSIGNED NOT NULL DEFAULT 0,
    sessions           INT UNSIGNED NOT NULL DEFAULT 0,
    bounces            INT UNSIGNED NOT NULL DEFAULT 0,
    total_duration_sec BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (site_id, stat_date),
    KEY idx_date (stat_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Roll-up harian per dimensi ---------------------------------------
CREATE TABLE IF NOT EXISTS daily_dimension_stats (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_id            BIGINT UNSIGNED NOT NULL,
    stat_date          DATE NOT NULL,
    dim_type           ENUM('path','referrer','country','city','device','os','browser','utm_source','utm_medium','utm_campaign','event','http_status') NOT NULL,
    dim_value          VARCHAR(512) NOT NULL,
    hits               INT UNSIGNED NOT NULL DEFAULT 0,
    unique_visitors    INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_dim (site_id, stat_date, dim_type, dim_value(191)),
    KEY idx_lookup (site_id, dim_type, stat_date, hits)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Riwayat probe uptime ---------------------------------------------
CREATE TABLE IF NOT EXISTS uptime_checks (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_id            BIGINT UNSIGNED NOT NULL,
    status             ENUM('up','down','degraded') NOT NULL,
    http_code          SMALLINT UNSIGNED NULL,
    latency_ms         INT UNSIGNED NOT NULL DEFAULT 0,
    error_message      VARCHAR(255) NULL,
    checked_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_site_checked (site_id, checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Insiden uptime & cooldown notifikasi ----------------------------
CREATE TABLE IF NOT EXISTS uptime_incidents (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_id            BIGINT UNSIGNED NOT NULL,
    started_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at        DATETIME NULL,
    last_notified_at   DATETIME NULL,
    reason             VARCHAR(255) NULL,
    consecutive_fails  INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_site_open (site_id, resolved_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Audit security header & TLS -------------------------------------
CREATE TABLE IF NOT EXISTS security_audits (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_id            BIGINT UNSIGNED NOT NULL,
    score              TINYINT UNSIGNED NOT NULL DEFAULT 0,
    grade              CHAR(1) NOT NULL DEFAULT 'F',
    https_redirect     TINYINT(1) NOT NULL DEFAULT 0,
    ssl_expires_at     DATE NULL,
    headers_json       TEXT NULL,
    issues_json        TEXT NULL,
    checked_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_site_checked (site_id, checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. Audit SEO lite --------------------------------------------------
CREATE TABLE IF NOT EXISTS seo_audits (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_id            BIGINT UNSIGNED NOT NULL,
    target_url         VARCHAR(512) NOT NULL,
    status_code        SMALLINT UNSIGNED NULL,
    title_len          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    meta_desc_len      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    h1_count           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    has_canonical      TINYINT(1) NOT NULL DEFAULT 0,
    robots_txt_ok      TINYINT(1) NOT NULL DEFAULT 0,
    sitemap_ok         TINYINT(1) NOT NULL DEFAULT 0,
    issues_json        TEXT NULL,
    checked_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_site_checked (site_id, checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- Tabel pendukung (ringan, berbasis DB agar hemat inode cPanel)
-- =====================================================================

CREATE TABLE IF NOT EXISTS sessions (
    id                 CHAR(64) NOT NULL COMMENT 'SHA256(session token)',
    user_id            BIGINT UNSIGNED NOT NULL,
    csrf_token         CHAR(64) NOT NULL,
    payload_json       TEXT NULL,
    expires_at         DATETIME NOT NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_user (user_id),
    KEY idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_resets (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id            BIGINT UNSIGNED NOT NULL,
    token_hash         CHAR(64) NOT NULL,
    expires_at         DATETIME NOT NULL,
    used_at            DATETIME NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_token (token_hash),
    KEY idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
    bucket             VARCHAR(120) NOT NULL,
    window_start       INT UNSIGNED NOT NULL,
    hits               INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (bucket, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS share_links (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_id            BIGINT UNSIGNED NOT NULL,
    user_id            BIGINT UNSIGNED NOT NULL,
    token              CHAR(40) NOT NULL,
    label              VARCHAR(100) NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at         DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_token (token),
    KEY idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_keys (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id            BIGINT UNSIGNED NOT NULL,
    name               VARCHAR(100) NOT NULL,
    key_hash           CHAR(64) NOT NULL,
    last_used_at       DATETIME NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at         DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_hash (key_hash),
    KEY idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS team_members (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_user_id      BIGINT UNSIGNED NOT NULL,
    member_user_id     BIGINT UNSIGNED NOT NULL,
    role               ENUM('viewer','analyst') NOT NULL DEFAULT 'viewer',
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_pair (owner_user_id, member_user_id),
    KEY idx_member (member_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alert_deliveries (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id            BIGINT UNSIGNED NOT NULL,
    site_id            BIGINT UNSIGNED NULL,
    channel            ENUM('email','webhook') NOT NULL,
    kind               VARCHAR(60) NOT NULL,
    dedupe_key         VARCHAR(191) NOT NULL,
    sent_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_dedupe (channel, kind, dedupe_key),
    KEY idx_user_sent (user_id, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cron_state (
    job_name           VARCHAR(60) NOT NULL,
    cursor_id          BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_run_at        DATETIME NULL,
    last_status        VARCHAR(40) NULL,
    meta_json          TEXT NULL,
    PRIMARY KEY (job_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
