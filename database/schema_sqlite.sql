-- ============================================================================
-- From — Mirror SQLite 3 Schema (Zero-config local & live preview fallback)
-- Identical logical tables and constraints to database/database.sql (MariaDB 10.11 / MySQL 8)
-- ============================================================================

PRAGMA foreign_keys = ON;
PRAGMA journal_mode = WAL;

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    plan_code TEXT NOT NULL DEFAULT 'free' CHECK (plan_code IN ('free','starter','premium')),
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','pending')),
    digest_frequency TEXT NOT NULL DEFAULT 'weekly' CHECK (digest_frequency IN ('none','daily','weekly')),
    webhook_url_enc TEXT NULL,
    webhook_secret_enc TEXT NULL,
    self_excluded INTEGER NOT NULL DEFAULT 0,
    is_admin INTEGER NOT NULL DEFAULT 0,
    email_verified_at TEXT NULL,
    totp_secret TEXT,
    totp_enabled INTEGER NOT NULL DEFAULT 0,
    session_epoch INTEGER NOT NULL DEFAULT 0,
    trial_used_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_users_plan_status ON users (plan_code, status);

CREATE TABLE IF NOT EXISTS sites (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    name TEXT NOT NULL DEFAULT '',
    site_key TEXT NOT NULL UNIQUE,
    domain TEXT NOT NULL,
    timezone TEXT NOT NULL DEFAULT 'Asia/Jakarta',
    is_active INTEGER NOT NULL DEFAULT 1,
    is_locked INTEGER NOT NULL DEFAULT 0,
    archive_reason TEXT NULL,
    uptime_enabled INTEGER NOT NULL DEFAULT 1,
    uptime_url TEXT NULL,
    uptime_fail_threshold INTEGER NOT NULL DEFAULT 3,
    custom_collector_domain TEXT NULL,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_sites_user_active ON sites (user_id, is_active, is_locked);
CREATE INDEX IF NOT EXISTS idx_sites_domain ON sites (domain);

CREATE TABLE IF NOT EXISTS subscriptions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL UNIQUE,
    plan_code TEXT NOT NULL DEFAULT 'free' CHECK (plan_code IN ('free','starter','premium')),
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('trial','active','past_due','expired')),
    amount_idr INTEGER NOT NULL DEFAULT 0,
    started_at TEXT NOT NULL DEFAULT (datetime('now')),
    current_period_start TEXT NOT NULL DEFAULT (datetime('now')),
    current_period_end TEXT NOT NULL,
    grace_until TEXT NULL,
    cancel_at_period_end INTEGER NOT NULL DEFAULT 0,
    downgrade_pending_selection INTEGER NOT NULL DEFAULT 0,
    downgraded_from TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_subscriptions_status_end ON subscriptions (status, current_period_end);

CREATE TABLE IF NOT EXISTS usage_monthly (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    site_id INTEGER NULL,
    period_ym TEXT NOT NULL,
    pageviews_count INTEGER NOT NULL DEFAULT 0,
    events_count INTEGER NOT NULL DEFAULT 0,
    quota_limit INTEGER NOT NULL DEFAULT 10000,
    grace_started_at TEXT NULL,
    grace_ends_at TEXT NULL,
    status TEXT NOT NULL DEFAULT 'ok' CHECK (status IN ('ok','warning_80','grace','paused')),
    notified_80 INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (user_id, period_ym),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_usage_site_period ON usage_monthly (site_id, period_ym);
CREATE INDEX IF NOT EXISTS idx_usage_status_period ON usage_monthly (period_ym, status);

CREATE TABLE IF NOT EXISTS payment_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    amount INTEGER NOT NULL DEFAULT 0,
    plan_code TEXT NOT NULL CHECK (plan_code IN ('free','starter','premium')),
    payment_method TEXT NOT NULL DEFAULT 'manual_transfer',
    reference_id TEXT NOT NULL UNIQUE,
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','paid','failed','expired','refunded')),
    notes TEXT NULL,
    payload_json TEXT NULL,
    verified_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_payment_user_created ON payment_logs (user_id, created_at);
CREATE INDEX IF NOT EXISTS idx_payment_status ON payment_logs (status, created_at);

CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NULL,
    action TEXT NOT NULL,
    ip_address TEXT NOT NULL DEFAULT 'masked',
    meta_json TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_audit_user_created ON audit_logs (user_id, created_at);
CREATE INDEX IF NOT EXISTS idx_audit_action_created ON audit_logs (action, created_at);

CREATE TABLE IF NOT EXISTS raw_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    visitor_hash TEXT NOT NULL,
    session_id TEXT NOT NULL,
    event_type TEXT NOT NULL DEFAULT 'pageview' CHECK (event_type IN ('pageview','heartbeat','custom','404')),
    event_name TEXT NULL,
    path TEXT NOT NULL DEFAULT '/',
    referrer_domain TEXT NOT NULL DEFAULT 'Direct',
    country_code TEXT NOT NULL DEFAULT 'XX',
    city TEXT NOT NULL DEFAULT 'Unknown',
    device_type TEXT NOT NULL DEFAULT 'desktop' CHECK (device_type IN ('desktop','mobile','tablet')),
    browser TEXT NOT NULL DEFAULT 'Other',
    os TEXT NOT NULL DEFAULT 'Other',
    search_engine TEXT,
    search_query TEXT,
    utm_source TEXT NULL,
    utm_medium TEXT NULL,
    utm_campaign TEXT NULL,
    duration_sec INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_raw_site_created ON raw_events (site_id, created_at);
CREATE INDEX IF NOT EXISTS idx_raw_site_session ON raw_events (site_id, session_id);
CREATE INDEX IF NOT EXISTS idx_raw_site_type_created ON raw_events (site_id, event_type, created_at);
CREATE INDEX IF NOT EXISTS idx_raw_created_at ON raw_events (created_at);

CREATE TABLE IF NOT EXISTS daily_site_stats (
    site_id INTEGER NOT NULL,
    stat_date TEXT NOT NULL,
    pageviews INTEGER NOT NULL DEFAULT 0,
    unique_visitors INTEGER NOT NULL DEFAULT 0,
    sessions INTEGER NOT NULL DEFAULT 0,
    bounces INTEGER NOT NULL DEFAULT 0,
    total_duration_sec INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (site_id, stat_date),
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_daily_stats_date ON daily_site_stats (stat_date);

CREATE TABLE IF NOT EXISTS daily_dimension_stats (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    stat_date TEXT NOT NULL,
    dim_type TEXT NOT NULL CHECK (dim_type IN ('page','referrer','country','city','device','browser','os','utm_source','utm_medium','utm_campaign','event','404_path')),
    dim_value TEXT NOT NULL,
    hits INTEGER NOT NULL DEFAULT 0,
    unique_visitors INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (site_id, stat_date, dim_type, dim_value),
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_dim_site_type_date ON daily_dimension_stats (site_id, dim_type, stat_date);

CREATE TABLE IF NOT EXISTS uptime_checks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('up','down','degraded')),
    http_code INTEGER NOT NULL DEFAULT 0,
    latency_ms INTEGER NOT NULL DEFAULT 0,
    error_message TEXT NULL,
    checked_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_uptime_site_checked ON uptime_checks (site_id, checked_at);

CREATE TABLE IF NOT EXISTS uptime_incidents (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    started_at TEXT NOT NULL DEFAULT (datetime('now')),
    resolved_at TEXT NULL,
    last_notified_at TEXT NULL,
    reason TEXT NOT NULL,
    consecutive_failures INTEGER NOT NULL DEFAULT 1,
    is_open INTEGER NOT NULL DEFAULT 1,
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_incidents_site_open ON uptime_incidents (site_id, is_open, started_at);

CREATE TABLE IF NOT EXISTS security_audits (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    score INTEGER NOT NULL DEFAULT 0,
    grade TEXT NOT NULL DEFAULT 'F',
    https_redirect INTEGER NOT NULL DEFAULT 0,
    ssl_expires_at TEXT NULL,
    headers_json TEXT NULL,
    recommendations_json TEXT NULL,
    error_message TEXT NULL,
    checked_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_security_site_checked ON security_audits (site_id, checked_at);

CREATE TABLE IF NOT EXISTS seo_audits (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    target_url TEXT NOT NULL,
    status_code INTEGER NOT NULL DEFAULT 0,
    title_len INTEGER NOT NULL DEFAULT 0,
    meta_desc_len INTEGER NOT NULL DEFAULT 0,
    h1_count INTEGER NOT NULL DEFAULT 0,
    has_canonical INTEGER NOT NULL DEFAULT 0,
    robots_txt_ok INTEGER NOT NULL DEFAULT 0,
    sitemap_ok INTEGER NOT NULL DEFAULT 0,
    score INTEGER NOT NULL DEFAULT 0,
    issues_json TEXT NULL,
    meta_json TEXT NULL,
    checked_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_seo_site_checked ON seo_audits (site_id, checked_at);

CREATE TABLE IF NOT EXISTS password_resets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    expires_at TEXT NOT NULL,
    used_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_pw_reset_user ON password_resets (user_id, expires_at);

CREATE TABLE IF NOT EXISTS share_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    token TEXT NOT NULL UNIQUE,
    is_active INTEGER NOT NULL DEFAULT 1,
    watermark_enabled INTEGER NOT NULL DEFAULT 1,
    views_count INTEGER NOT NULL DEFAULT 0,
    last_viewed_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_share_user_site ON share_links (user_id, site_id);

CREATE TABLE IF NOT EXISTS api_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    name TEXT NOT NULL DEFAULT 'Read-Only API Key',
    key_prefix TEXT NOT NULL,
    key_hash TEXT NOT NULL UNIQUE,
    last_used_at TEXT NULL,
    revoked_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_api_key_user ON api_keys (user_id, revoked_at);

CREATE TABLE IF NOT EXISTS team_members (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL,
    member_user_id INTEGER NULL,
    invited_email TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'viewer' CHECK (role IN ('admin','viewer')),
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','active','revoked')),
    invite_token_hash TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (owner_user_id, invited_email),
    FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_team_member_user ON team_members (member_user_id, status);

CREATE TABLE IF NOT EXISTS rate_limits (
    bucket_key TEXT NOT NULL,
    window_start INTEGER NOT NULL,
    hits INTEGER NOT NULL DEFAULT 1,
    expires_at INTEGER NOT NULL,
    PRIMARY KEY (bucket_key, window_start)
);
CREATE INDEX IF NOT EXISTS idx_rate_expires ON rate_limits (expires_at);

CREATE TABLE IF NOT EXISTS notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    site_id INTEGER NULL,
    type TEXT NOT NULL,
    severity TEXT NOT NULL DEFAULT 'info' CHECK (severity IN ('info','warning','critical')),
    title TEXT NOT NULL,
    message TEXT NOT NULL,
    is_read INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_notif_user_read ON notifications (user_id, is_read, created_at);

CREATE TABLE IF NOT EXISTS cron_state (
    task_name TEXT PRIMARY KEY,
    last_run_at TEXT NULL,
    last_status TEXT NOT NULL DEFAULT 'never',
    last_meta_json TEXT NULL
);

CREATE TABLE IF NOT EXISTS bot_hits (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    bot_name TEXT NOT NULL DEFAULT 'Unknown bot',
    path TEXT NOT NULL DEFAULT '/',
    country_code TEXT NOT NULL DEFAULT 'XX',
    user_agent_family TEXT NOT NULL DEFAULT 'Other',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS app_settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT,
    is_secret INTEGER NOT NULL DEFAULT 0,
    updated_by INTEGER,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS email_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    to_email TEXT NOT NULL,
    subject TEXT NOT NULL,
    body TEXT NOT NULL,
    transport TEXT NOT NULL DEFAULT 'log',
    status TEXT NOT NULL DEFAULT 'queued',
    attempts INTEGER NOT NULL DEFAULT 0,
    last_error TEXT,
    sent_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_outbox_status ON email_outbox (status, created_at);

CREATE TABLE IF NOT EXISTS email_verifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    expires_at TEXT NOT NULL,
    used_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_email_verif_user ON email_verifications (user_id, expires_at);

CREATE TABLE IF NOT EXISTS alert_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    rule_type TEXT NOT NULL,
    threshold REAL NOT NULL DEFAULT 0,
    window_minutes INTEGER NOT NULL DEFAULT 60,
    channel TEXT NOT NULL DEFAULT 'email',
    is_active INTEGER NOT NULL DEFAULT 1,
    last_triggered_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_alert_rules_site ON alert_rules (site_id, is_active);

CREATE TABLE IF NOT EXISTS annotations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    label TEXT NOT NULL,
    category TEXT NOT NULL DEFAULT 'note',
    happened_on TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_annotations_site ON annotations (site_id, happened_on);

CREATE TABLE IF NOT EXISTS goals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    match_type TEXT NOT NULL DEFAULT 'path',
    match_value TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_goals_site ON goals (site_id, is_active);

CREATE TABLE IF NOT EXISTS web_vitals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL,
    metric TEXT NOT NULL,
    value REAL NOT NULL,
    rating TEXT NOT NULL DEFAULT 'unknown',
    path TEXT,
    device_type TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_vitals_site ON web_vitals (site_id, created_at);
