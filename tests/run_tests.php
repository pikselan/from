<?php

declare(strict_types=1);

/**
 * From — Automated Test Suite
 *
 * Runs entirely offline against an isolated throw-away SQLite database
 * (storage/testsuite-<pid>.db) so it never touches production data.
 *
 * Usage:
 *   php tests/run_tests.php                 # full suite
 *   php tests/run_tests.php --verbose       # list every assertion
 *   php tests/run_tests.php --group=core    # only one group
 *   node tools/php-wasm-runner.js cli tests/run_tests.php
 *
 * Coverage: crypto, SSRF guard, plan matrix, auth, sites & share links,
 * roll-up/analytics/export, billing webhook idempotency, alerts & cooldown,
 * uptime classification, SEO analyzer and security header grading.
 */

if (PHP_SAPI !== 'cli' && !defined('FROM_CLI_MODE')) {
    http_response_code(403);
    exit("This test runner is CLI only.\n");
}

$rootDir = dirname(__DIR__);
$dbFile = $rootDir . '/storage/testsuite-' . getmypid() . '.db';
@unlink($dbFile);

// Force an isolated SQLite database before the application bootstraps.
putenv('DB_DRIVER=sqlite');
putenv('DB_SQLITE_PATH=' . $dbFile);
putenv('FROM_CLI_MODE=1');
putenv('APP_ENV=local');

if (!defined('FROM_CLI_MODE')) {
    define('FROM_CLI_MODE', true);
}

require_once $rootDir . '/src/bootstrap.php';

use From\Core\Cache;
use From\Core\Chart;
use From\Core\Config;
use From\Core\Crypto;
use From\Core\Database;
use From\Core\I18n;
use From\Core\Security;
use From\Core\SsrfGuard;
use From\Services\AdminService;
use From\Services\ReportExportService;
use From\Services\ReportService;
use From\Services\AlertRuleService;
use From\Services\AlertService;
use From\Services\GrowthService;
use From\Services\InvoiceService;
use From\Services\MailService;
use From\Services\OpsService;
use From\Services\TotpService;
use From\Services\VitalsService;
use From\Services\AnalyticsService;
use From\Services\AuthService;
use From\Services\BillingService;
use From\Services\ExportService;
use From\Services\RollupService;
use From\Services\SecurityAuditService;
use From\Services\SettingsService;
use From\Services\SeoAuditService;
use From\Services\SiteService;
use From\Services\SubscriptionService;
use From\Services\UptimeService;

$options = [];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--group=')) {
        $options['group'] = substr($arg, 8);
    } elseif ($arg === '--verbose' || $arg === '-v') {
        $options['verbose'] = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php tests/run_tests.php [--verbose] [--group=schema|core|plans|auth|sites|analytics|billing|billing_gate|monitoring|audits|settings|admin|config|reports|ops]\n";
        exit(0);
    }
}

final class Suite
{
    /** @var list<array{group: string, name: string, ok: bool, detail: string}> */
    public array $results = [];
    public string $group = 'general';
    public bool $verbose = false;
    private int $assertions = 0;

    public function startGroup(string $name): void
    {
        $this->group = $name;
        echo "\n== {$name} ==\n";
    }

    public function assertTrue(string $name, bool $condition, mixed $detail = null): bool
    {
        return $this->record($name, $condition, $detail);
    }

    public function assertFalse(string $name, bool $condition, mixed $detail = null): bool
    {
        return $this->record($name, !$condition, $detail);
    }

    public function assertSame(string $name, mixed $expected, mixed $actual): bool
    {
        return $this->record($name, $expected === $actual, ['expected' => $expected, 'actual' => $actual]);
    }

    public function assertContains(string $name, string $needle, string $haystack): bool
    {
        return $this->record($name, $needle !== '' && str_contains($haystack, $needle), ['needle' => $needle]);
    }

    public function assertThrows(string $name, string $exceptionClass, callable $fn): bool
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            return $this->record($name, $e instanceof $exceptionClass, get_class($e) . ': ' . $e->getMessage());
        }
        return $this->record($name, false, 'no exception thrown');
    }

    public function record(string $name, bool $ok, mixed $detail = null): bool
    {
        $this->assertions++;
        $this->results[] = [
            'group' => $this->group,
            'name' => $name,
            'ok' => $ok,
            'detail' => $detail === null ? '' : (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ];
        if (!$ok || $this->verbose) {
            echo ($ok ? '  PASS ' : '  FAIL ') . $name;
            if ($detail !== null && (!is_bool($detail))) {
                echo ' :: ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            echo "\n";
        }
        return $ok;
    }

    public function total(): int
    {
        return $this->assertions;
    }

    /** @return list<array{group: string, name: string, ok: bool, detail: string}> */
    public function failures(): array
    {
        return array_values(array_filter($this->results, static fn(array $r): bool => !$r['ok']));
    }
}

$suite = new Suite();
$suite->verbose = !empty($options['verbose']);
$only = $options['group'] ?? null;
$shouldRun = static fn(string $group): bool => $only === null || $only === $group;

Config::set('app.billing_webhook_secret', 'test-webhook-secret');
Config::set('security.allow_private_probes_for_tests', false);
Cache::clearNamespace('alert_cd');
Cache::clearNamespace('realtime');

$suite->record('isolated test database created', is_file($dbFile) || Database::driver() === 'sqlite', $dbFile);

// ---------------------------------------------------------------------------
// 0. Schema integrity (MySQL DDL + SQLite mirror must stay in sync)
// ---------------------------------------------------------------------------
if ($shouldRun('schema')) {
    $suite->startGroup('schema');

    $mysqlSchema = (string) file_get_contents($rootDir . '/database/database.sql');
    $sqliteSchema = (string) file_get_contents($rootDir . '/database/schema_sqlite.sql');

    $suite->assertTrue('schema: mysql DDL present', strlen($mysqlSchema) > 1000, strlen($mysqlSchema));
    $suite->assertTrue('schema: sqlite DDL present', strlen($sqliteSchema) > 1000, strlen($sqliteSchema));

    // Backtick balance per line catches malformed identifiers such as `dim_value(191)`
    // which made MySQL report "error in your SQL syntax ... near 'idx_dim_site_type_date'".
    $unbalanced = [];
    foreach (explode("\n", $mysqlSchema) as $lineNo => $line) {
        if (substr_count($line, '`') % 2 !== 0) {
            $unbalanced[] = ($lineNo + 1) . ': ' . trim($line);
        }
    }
    $suite->assertSame('schema: every DDL line has balanced backticks', [], $unbalanced);

    // Index prefix lengths must sit OUTSIDE the identifier: `col`(191) — never `col(191)`.
    $suite->assertSame(
        'schema: no index prefix hidden inside a backticked identifier',
        0,
        preg_match_all('/`[a-z0-9_]+\(\s*\d+\s*\)`/i', $mysqlSchema)
    );

    preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)? `(\w+)` \((.*?)\n\) ENGINE/s', $mysqlSchema, $mysqlTables, PREG_SET_ORDER);
    preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \((.*?)\n\);/s', $sqliteSchema, $sqliteTables, PREG_SET_ORDER);
    $suite->assertSame('schema: 28 tables in mysql DDL', 28, count($mysqlTables));
    $suite->assertSame('schema: 28 tables in sqlite DDL', 28, count($sqliteTables));

    $mysqlByName = [];
    foreach ($mysqlTables as $table) {
        preg_match_all('/^\s*`(\w+)`\s+[A-Z]/m', $table[2], $cols);
        $mysqlByName[$table[1]] = ['cols' => $cols[1], 'body' => $table[2]];
    }
    $sqliteByName = [];
    foreach ($sqliteTables as $table) {
        preg_match_all('/^\s{4}(\w+)\s+/m', $table[2], $cols);
        $sqliteByName[$table[1]] = array_values(array_filter(
            $cols[1],
            static fn(string $c): bool => !in_array(strtoupper($c), ['PRIMARY', 'UNIQUE', 'FOREIGN', 'CHECK', 'CONSTRAINT', 'KEY', 'INDEX'], true)
        ));
    }

    $suite->assertSame('schema: both DDLs declare the same tables', array_keys($mysqlByName), array_keys($sqliteByName));

    $columnDrift = [];
    foreach ($mysqlByName as $table => $info) {
        if (($sqliteByName[$table] ?? []) !== $info['cols']) {
            $columnDrift[$table] = ['mysql' => $info['cols'], 'sqlite' => $sqliteByName[$table] ?? []];
        }
    }
    $suite->assertSame('schema: column lists identical across engines', [], $columnDrift);

    // Foreign keys must reference a column of the exact same type (MySQL errno 3780).
    $typeByName = [];
    foreach ($mysqlByName as $table => $info) {
        foreach ($info['cols'] as $index => $col) {
            if (preg_match('/^\s*`' . preg_quote($col, '/') . '`\s+([A-Z]+(?: UNSIGNED)?)/m', $info['body'], $m)) {
                $typeByName[$table][$col] = $m[1];
            }
        }
    }
    $fkMismatch = [];
    foreach ($mysqlByName as $table => $info) {
        preg_match_all('/CONSTRAINT `(\w+)` FOREIGN KEY \(`(\w+)`\) REFERENCES `(\w+)` \(`(\w+)`\)/', $info['body'], $fks, PREG_SET_ORDER);
        foreach ($fks as $fk) {
            $src = $typeByName[$table][$fk[2]] ?? null;
            $dst = $typeByName[$fk[3]][$fk[4]] ?? null;
            if ($src === null || $dst === null || $src !== $dst) {
                $fkMismatch[] = "{$table}.{$fk[2]}({$src}) -> {$fk[3]}.{$fk[4]}({$dst})";
            }
        }
    }
    $suite->assertSame('schema: foreign key column types match referenced keys', [], $fkMismatch);

    $suite->assertSame('schema: every table declares a primary key', 0, count(array_filter(
        $mysqlByName,
        static fn(array $info): bool => !str_contains($info['body'], 'PRIMARY KEY')
    )));

    $duplicateIndexes = [];
    foreach ($mysqlByName as $table => $info) {
        preg_match_all('/(?:UNIQUE )?KEY `(\w+)`/', $info['body'], $idx);
        $dupes = array_keys(array_filter(array_count_values($idx[1]), static fn(int $n): bool => $n > 1));
        if ($dupes !== []) {
            $duplicateIndexes[] = $table . ': ' . implode(',', $dupes);
        }
    }
    $suite->assertSame('schema: index names unique per table', [], $duplicateIndexes);

    $liveTables = array_values(array_map(
        static fn(array $row): string => (string) $row['name'],
        Database::fetchAll("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")
    ));
    $declaredTables = array_keys($sqliteByName);
    sort($liveTables);
    sort($declaredTables);
    $suite->assertSame('schema: live sqlite DB exposes the same tables', $declaredTables, $liveTables);
}

// ---------------------------------------------------------------------------
// 1. Core: crypto, masking, SSRF guard, security helpers
// ---------------------------------------------------------------------------
if ($shouldRun('core')) {
    $suite->startGroup('core');

    $plain = 'https://hooks.example.com/from?token=abc123';
    $enc = Crypto::encrypt($plain);
    $suite->assertTrue('crypto: ciphertext differs from plaintext', $enc !== null && !str_contains((string) $enc, 'hooks.example.com'), $enc);
    $suite->assertSame('crypto: decrypt round-trip', $plain, Crypto::decrypt($enc));
    $suite->assertTrue('crypto: encrypting twice yields distinct IVs', Crypto::encrypt('same') !== Crypto::encrypt('same'));
    $tampered = substr((string) $enc, 0, -6) . 'AAAAAA';
    $suite->assertTrue('crypto: tampered payload rejected', Crypto::decrypt($tampered) === null, $tampered);
    $suite->assertTrue('crypto: garbage payload rejected', Crypto::decrypt('not-base64-at-all!!') === null);
    $masked = Crypto::maskSecret($plain);
    $suite->assertTrue('crypto: maskSecret hides the middle', str_contains($masked, '*') && !str_contains($masked, 'hooks.example.com/from'), $masked);

    foreach (['127.0.0.1', '10.0.0.5', '172.16.4.4', '192.168.1.10', '169.254.169.254', '::1', 'fd00::1', '::ffff:127.0.0.1'] as $ip) {
        $suite->assertTrue("ssrf: blocks private IP {$ip}", SsrfGuard::isBlockedIp($ip), $ip);
    }
    foreach (['8.8.8.8', '1.1.1.1', '93.184.216.34'] as $ip) {
        $suite->assertFalse("ssrf: allows public IP {$ip}", SsrfGuard::isBlockedIp($ip), $ip);
    }
    foreach (['localhost', 'metadata.google.internal', 'app.localhost', 'x.internal'] as $host) {
        $suite->assertTrue("ssrf: blocks dangerous hostname {$host}", SsrfGuard::isBlockedHostname($host), $host);
    }

    $rejections = [
        'http://127.0.0.1:8080/' => 'loopback IPv4',
        'http://localhost/hook' => 'localhost hostname',
        'http://169.254.169.254/latest/meta-data/' => 'cloud metadata',
        'ftp://example.com/file' => 'non-http scheme',
        'http://user:pass@example.com/' => 'embedded credentials',
        'http://example.com:70000/' => 'out-of-range port',
    ];
    foreach ($rejections as $url => $label) {
        $check = SsrfGuard::validateUrl($url, false);
        $suite->assertFalse("ssrf: validateUrl rejects {$label}", (bool) $check['valid'], $url);
    }

    $blockedFetch = SsrfGuard::safeHttpFetch('http://127.0.0.1:9/', ['timeout' => 2, 'retries' => 0]);
    $suite->assertTrue('ssrf: safeHttpFetch marks blocked requests', !empty($blockedFetch['ssrf_blocked']) && $blockedFetch['status_code'] === 0, $blockedFetch['error'] ?? null);

    $suite->assertTrue('security: normalizeDomain strips scheme/path/www', Security::normalizeDomain('https://WWW.Example.COM/path?q=1') === 'example.com', Security::normalizeDomain('https://WWW.Example.COM/path?q=1'));
    $suite->assertTrue('security: valid domain accepted', Security::isValidDomain('warungkopi.example.id'));
    $suite->assertFalse('security: invalid domain rejected', Security::isValidDomain('not a domain'));
    $suite->assertSame('security: e() escapes html', '&lt;script&gt;alert(1)&lt;/script&gt;', Security::e('<script>alert(1)</script>'));
}

// ---------------------------------------------------------------------------
// 2. Plan matrix & subscription rules
// ---------------------------------------------------------------------------
if ($shouldRun('plans')) {
    $suite->startGroup('plans');

    $free = Config::plan('free');
    $starter = Config::plan('starter');
    $premium = Config::plan('premium');

    $suite->assertTrue('plans: domain limits escalate', $free['max_domains'] < $starter['max_domains'] && $starter['max_domains'] < $premium['max_domains'], [$free['max_domains'], $starter['max_domains'], $premium['max_domains']]);
    $suite->assertTrue('plans: retention escalates', $free['retention_days'] < $starter['retention_days'] && $starter['retention_days'] < $premium['retention_days']);
    $suite->assertFalse('plans: Free has no export', !empty($free['export_csv']) || !empty($free['export_xlsx']));
    $suite->assertTrue('plans: xlsx is Premium only', !empty($premium['export_xlsx']) && empty($starter['export_xlsx']));
    $suite->assertTrue('plans: Free has manual audit limit 1/day', (int) $free['security_manual_per_day'] === 1);
    $suite->assertFalse('plans: Free has no uptime/alert features', !empty($free['uptime_auto']) || !empty($free['uptime_alerts']) || !empty($free['webhook_alerts']));
    $suite->assertTrue('plans: Premium unlocks webhook + CNAME + API key + team', !empty($premium['webhook_alerts']) && !empty($premium['custom_cname']) && !empty($premium['api_key']) && !empty($premium['team_members']));
    $suite->assertTrue('plans: Starter allows exports but no API key', !empty($starter['export_csv']) && empty($starter['api_key']));
    $suite->assertTrue('plans: rank ordering', SubscriptionService::planRank('free') < SubscriptionService::planRank('starter') && SubscriptionService::planRank('starter') < SubscriptionService::planRank('premium'));
    $suite->assertSame('plans: unknown plan falls back to free', 'free', Config::plan('does-not-exist')['code']);

    $userId = (int) (AuthService::register('Plan Tester', 'plan.tester@example.test', 'SecretFrom2026!')['user_id'] ?? 0);
    $suite->assertTrue('subscription: user registered on Free', $userId > 0);
    $billing = SubscriptionService::ensureUserBilling($userId);
    $suite->assertSame('subscription: default plan is free', 'free', $billing['plan']['code']);

    SubscriptionService::changePlan($userId, 'premium', 'active');
    $billing = SubscriptionService::ensureUserBilling($userId);
    $suite->assertSame('subscription: upgrade to premium applied', 'premium', $billing['plan']['code']);
    $suite->assertThrows('subscription: unknown plan rejected', \InvalidArgumentException::class, static fn() => SubscriptionService::changePlan($userId, 'ultimate', 'active'));

    // Downgrade lock (Invariant #6): Premium -> Free keeps only one active domain.
    for ($i = 1; $i <= 3; $i++) {
        SiteService::createSite($userId, ['name' => 'Locked ' . $i, 'domain' => 'lock' . $i . '.example.test'], $userId);
    }
    $activeSites = array_values(array_filter(SiteService::listSites($userId), static fn(array $s): bool => (int) $s['is_active'] === 1 && (int) $s['is_locked'] === 0));
    $suite->assertSame('subscription: premium tenant holds 3 active domains', 3, count($activeSites));

    SubscriptionService::changePlan($userId, 'free', 'active');
    $afterDowngrade = SiteService::listSites($userId);
    $locked = array_values(array_filter($afterDowngrade, static fn(array $s): bool => (int) $s['is_locked'] === 1));
    $activeAfter = array_values(array_filter($afterDowngrade, static fn(array $s): bool => (int) $s['is_active'] === 1 && (int) $s['is_locked'] === 0));
    $suite->assertSame('subscription: downgrade locks extra domains', 2, count($locked));
    $suite->assertSame('subscription: downgrade keeps exactly one active domain', 1, count($activeAfter));

    $suite->assertThrows('sites: free plan domain limit enforced', \DomainException::class, static function () use ($userId): void {
        SiteService::createSite($userId, ['name' => 'Extra', 'domain' => 'extra.example.test'], $userId);
    });
}

// ---------------------------------------------------------------------------
// 3. Auth, sessions, API keys
// ---------------------------------------------------------------------------
if ($shouldRun('auth')) {
    $suite->startGroup('auth');

    $email = 'auth.user@example.test';
    $suite->assertTrue('auth: short password rejected', !empty(AuthService::register('A', $email, 'short')['error']));
    $nameError = (string) (AuthService::register('A', $email, 'SecretFrom2026!')['error'] ?? '');
    $suite->assertContains('auth: validation message follows the page language (English default)', 'between 2 and 120', $nameError);
    $passwordError = (string) (AuthService::register('Auth User', 'lang.check@example.test', 'short')['error'] ?? '');
    $suite->assertContains('auth: password error is translated, not hardcoded', 'at least 8 characters', $passwordError);
    $suite->assertTrue('auth: invalid email rejected', !empty(AuthService::register('Auth User', 'not-an-email', 'SecretFrom2026!')['error']));

    $reg = AuthService::register('Auth User', $email, 'SecretFrom2026!');
    $suite->assertTrue('auth: registration succeeds', !empty($reg['ok']), $reg);
    $userId = (int) ($reg['user_id'] ?? 0);
    $suite->assertTrue('auth: duplicate email rejected', !empty(AuthService::register('Auth User', $email, 'SecretFrom2026!')['error']));

    $suite->assertTrue('auth: wrong password rejected', !empty(AuthService::login($email, 'WrongPassword1!')['error']));
    $suite->assertTrue('auth: correct password accepted', !empty(AuthService::login($email, 'SecretFrom2026!')['ok']));

    $suite->assertTrue('auth: password change requires current password', !empty(AuthService::changePassword($userId, 'nope', 'BrandNew2026!')['error']));
    $suite->assertTrue('auth: password change with valid current password', !empty(AuthService::changePassword($userId, 'SecretFrom2026!', 'BrandNew2026!')['ok']));
    $suite->assertTrue('auth: login works with new password', !empty(AuthService::login($email, 'BrandNew2026!')['ok']));

    $reset = AuthService::requestPasswordReset($email, 'http://localhost');
    $suite->assertTrue('auth: password reset token issued', !empty($reset['ok']), $reset);
    $suite->assertTrue('auth: reset with bogus token rejected', !empty(AuthService::resetPassword('bogus-token', 'AnotherPass2026!')['error']));

    $auditRows = (int) Database::fetchValue('SELECT COUNT(*) FROM audit_logs WHERE user_id = ?', [$userId]);
    $suite->assertTrue('auth: audit log records account events', $auditRows >= 2, $auditRows);

    // Read-only API keys respect plan gating.
    $suite->assertThrows('auth: free plan cannot create API keys', \DomainException::class, static fn() => BillingService::createApiKey($userId, 'free'));
    SubscriptionService::changePlan($userId, 'premium', 'active');
    $key = BillingService::createApiKey($userId, 'premium', 'Suite Key');
    $suite->assertTrue('auth: premium API key created with prefix', str_starts_with((string) $key['raw_key'], 'from_ro_'), $key['key_prefix']);
    $suite->assertSame('auth: API key stored hashed', hash('sha256', (string) $key['raw_key']), (string) Database::fetchValue('SELECT key_hash FROM api_keys WHERE id = ?', [(int) $key['id']]));

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $key['raw_key'];
    $apiAuth = AuthService::authenticateReadOnlyApiKey();
    $suite->assertTrue('auth: read-only key authenticates', $apiAuth !== null && (int) $apiAuth['user']['id'] === $userId, $apiAuth['user']['id'] ?? null);
    $suite->assertTrue('auth: API key session flagged read-only', !empty($apiAuth['read_only']), $apiAuth['read_only'] ?? null);
    $suite->assertSame('auth: API key role is api_readonly', 'api_readonly', (string) ($apiAuth['user']['team_role'] ?? ''));

    BillingService::revokeApiKey($userId, (int) $key['id']);
    $suite->assertTrue('auth: revoked key no longer authenticates', AuthService::authenticateReadOnlyApiKey() === null);
    unset($_SERVER['HTTP_AUTHORIZATION']);
}

// ---------------------------------------------------------------------------
// 4. Sites, share links, embed snippet & custom CNAME
// ---------------------------------------------------------------------------
if ($shouldRun('sites')) {
    $suite->startGroup('sites');

    $reg = AuthService::register('Site Owner', 'sites.owner@example.test', 'SecretFrom2026!', 'premium');
    $userId = (int) ($reg['user_id'] ?? 0);
    $suite->assertTrue('sites: premium owner registered', $userId > 0);

    $site = SiteService::createSite($userId, ['name' => 'Warung Kopi', 'domain' => 'https://WarungKopi.Example.ID/menu', 'timezone' => 'Asia/Jakarta'], $userId);
    $suite->assertSame('sites: domain normalized on create', 'warungkopi.example.id', $site['domain']);
    $suite->assertSame('sites: timezone persisted', 'Asia/Jakarta', $site['timezone']);
    $suite->assertTrue('sites: site_key is 16 alphanumeric chars', (bool) preg_match('/^[a-z0-9]{16}$/', (string) $site['site_key']), $site['site_key']);
    $suite->assertFalse('sites: no raw IP column stored', in_array('ip_address', array_keys($site), true) || in_array('last_ip', array_keys($site), true));

    $suite->assertThrows('sites: duplicate domain rejected', \InvalidArgumentException::class, static fn() => SiteService::createSite($userId, ['domain' => 'warungkopi.example.id'], $userId));
    $suite->assertThrows('sites: invalid domain rejected', \InvalidArgumentException::class, static fn() => SiteService::createSite($userId, ['domain' => 'not a domain!!'], $userId));
    $suite->assertThrows('sites: cross-tenant access blocked', \InvalidArgumentException::class, static function () use ($userId, $site): void {
        $other = SiteService::createSite($userId, ['domain' => 'second.example.id'], $userId);
        SiteService::updateSite($userId + 1000, (int) $other['id'], ['name' => 'Hijack']);
    });

    $rotated = SiteService::regenerateSiteKey($userId, (int) $site['id']);
    $suite->assertTrue('sites: site_key rotation changes the key', $rotated['site_key'] !== $site['site_key'], $rotated['site_key']);

    $share = SiteService::createOrGetShareLink($userId, (int) $site['id']);
    $suite->assertTrue('sites: share token generated (>= 32 chars)', strlen((string) $share['token']) >= 32, strlen((string) $share['token']));
    $suite->assertSame('sites: share token resolves to the same site', (int) $site['id'], (int) (SiteService::getShareByToken((string) $share['token'])['site']['id'] ?? 0));
    $suite->assertTrue('sites: unknown share token returns null', SiteService::getShareByToken('nope-nope-nope') === null);
    SiteService::revokeShareLink($userId, (int) $site['id']);
    $suite->assertTrue('sites: revoked share token stops resolving', SiteService::getShareByToken((string) $share['token']) === null);

    $embed = SiteService::buildEmbedSnippet($site, 'https://from.app', false);
    $suite->assertContains('sites: embed snippet references tracking script', '/t.js', (string) ($embed['snippet'] ?? ''));
    $suite->assertContains('sites: embed snippet carries site key', (string) $site['site_key'], (string) ($embed['snippet'] ?? ''));
    $custom = SiteService::buildEmbedSnippet(array_merge($site, ['custom_collector_domain' => 'stats.example.id']), 'https://from.app', true);
    $suite->assertContains('sites: custom CNAME used in embed when allowed', 'stats.example.id', (string) ($custom['snippet'] ?? ''));

    SiteService::setSelfExclusion($userId, true);
    $suite->assertSame('sites: self-exclusion persisted', 1, (int) Database::fetchValue('SELECT self_excluded FROM users WHERE id = ?', [$userId]));

    // Pesan galat harus tepat: domain duplikat dicek SEBELUM batas paket, supaya
    // tenant paket Free tidak diberi tahu "batas domain tercapai" saat mengulang
    // domain yang sama.
    $freeOwner = (int) (AuthService::register('Free Domain Owner', 'free.domain@example.test', 'SecretFrom2026!')['user_id'] ?? 0);
    SiteService::createSite($freeOwner, ['domain' => 'satu.example.test'], $freeOwner);
    $duplicateMessage = '';
    try {
        SiteService::createSite($freeOwner, ['domain' => 'satu.example.test'], $freeOwner);
    } catch (\Throwable $e) {
        $duplicateMessage = get_class($e) . ': ' . $e->getMessage();
    }
    $suite->assertContains('sites: duplicate on a full plan reports the duplicate, not the limit', 'InvalidArgumentException', $duplicateMessage);
    $suite->assertContains('sites: duplicate message mentions the domain already registered', 'already registered', $duplicateMessage);
    $limitMessage = '';
    try {
        SiteService::createSite($freeOwner, ['domain' => 'dua.example.test'], $freeOwner);
    } catch (\Throwable $e) {
        $limitMessage = get_class($e) . ': ' . $e->getMessage();
    }
    $suite->assertContains('sites: a new domain on a full plan still reports the plan limit', 'DomainException', $limitMessage);
    $suite->assertContains('sites: plan limit message is localized through t()', 'at most', $limitMessage);
}

// ---------------------------------------------------------------------------
// 5. Rollup, analytics, export
// ---------------------------------------------------------------------------
if ($shouldRun('analytics')) {
    $suite->startGroup('analytics');

    $reg = AuthService::register('Analytics Owner', 'analytics.owner@example.test', 'SecretFrom2026!', 'premium');
    $userId = (int) ($reg['user_id'] ?? 0);
    $site = SiteService::createSite($userId, ['name' => 'Analytics Site', 'domain' => 'analytics.example.test'], $userId);
    $siteId = (int) $site['id'];
    $plan = Config::plan('premium');

    $insert = static function (string $date, string $visitor, string $session, int $duration, string $path, string $country, string $device, string $type = 'pageview') use ($siteId): void {
        Database::execute(
            'INSERT INTO raw_events (site_id, event_type, path, visitor_hash, session_id, referrer_domain, country_code, device_type, browser, os, duration_sec, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$siteId, $type, $path, hash('sha256', $visitor), $session, 'https://google.com/', $country, $device, 'Chrome', 'Linux', $duration, $date . ' 03:00:00']
        );
    };

    $today = gmdate('Y-m-d');
    $yesterday = gmdate('Y-m-d', time() - 86400);
    $insert($yesterday, 'v1', 's1', 30, '/', 'Indonesia', 'desktop');
    $insert($yesterday, 'v1', 's1', 15, '/menu', 'Indonesia', 'desktop');
    $insert($yesterday, 'v2', 's2', 10, '/', 'Singapore', 'mobile');
    $insert($yesterday, 'v3', 's3', 20, '/promo', 'Indonesia', 'desktop', '404');
    $insert($today, 'v4', 's4', 25, '/', 'Indonesia', 'mobile');

    RollupService::rollupSiteDate($siteId, $yesterday);
    $stats = Database::fetchOne('SELECT * FROM daily_site_stats WHERE site_id = ? AND stat_date = ?', [$siteId, $yesterday]);
    $suite->assertTrue('rollup: daily row created', $stats !== null);
    $suite->assertSame('rollup: pageviews aggregated', 3, (int) $stats['pageviews']);
    $suite->assertSame('rollup: unique visitors aggregated', 3, (int) $stats['unique_visitors']);
    $suite->assertSame('rollup: sessions aggregated (pageviews only)', 2, (int) $stats['sessions']);
    $suite->assertSame('rollup: duration summed (404 excluded)', 55, (int) $stats['total_duration_sec']);

    RollupService::rollupSiteDate($siteId, $yesterday);
    $again = Database::fetchOne('SELECT * FROM daily_site_stats WHERE site_id = ? AND stat_date = ?', [$siteId, $yesterday]);
    $suite->assertSame('rollup: idempotent (no duplicate rows)', (int) $stats['pageviews'], (int) $again['pageviews']);
    $suite->assertSame('rollup: single row per site/day', 1, (int) Database::fetchValue('SELECT COUNT(*) FROM daily_site_stats WHERE site_id = ? AND stat_date = ?', [$siteId, $yesterday]));

    $pathDim = (int) Database::fetchValue("SELECT SUM(hits) FROM daily_dimension_stats WHERE site_id = ? AND stat_date = ? AND dim_type = 'page'", [$siteId, $yesterday]);
    $suite->assertSame('rollup: page dimension hits match pageviews', 3, $pathDim);
    $suite->assertTrue('rollup: country dimension recorded', (int) Database::fetchValue("SELECT COUNT(*) FROM daily_dimension_stats WHERE site_id = ? AND dim_type = 'country'", [$siteId]) >= 2);
    $suite->assertTrue('rollup: 404 dimension recorded', (int) Database::fetchValue("SELECT SUM(hits) FROM daily_dimension_stats WHERE site_id = ? AND dim_type = '404_path'", [$siteId]) >= 1);

    $analytics = AnalyticsService::getSiteAnalytics($site, $plan, '7d');
    $suite->assertTrue('analytics: payload has KPI block', isset($analytics['kpis']), array_keys($analytics));
    $suite->assertTrue('analytics: total pageviews >= 3', (int) $analytics['kpis']['pageviews'] >= 3, $analytics['kpis']['pageviews'] ?? null);
    $suite->assertTrue('analytics: trend series spans the range', count($analytics['trend'] ?? []) >= 2, count($analytics['trend'] ?? []));
    $suite->assertTrue('analytics: page dimension surfaced', count($analytics['dimensions']['page'] ?? []) >= 1, array_keys($analytics['dimensions'] ?? []));
    $suite->assertTrue('analytics: realtime payload present', isset($analytics['realtime']), array_keys($analytics));
    $suite->assertTrue('analytics: premium exposes browser dimension', array_key_exists('browser', $analytics['dimensions'] ?? []), array_keys($analytics['dimensions'] ?? []));
    $suite->assertTrue('analytics: premium plan gates open', !empty($analytics['plan_gates']['export_xlsx']) && !empty($analytics['plan_gates']['city']), $analytics['plan_gates']);

    $freeAnalytics = AnalyticsService::getSiteAnalytics($site, Config::plan('free'), '7d');
    $suite->assertFalse('analytics: free plan hides premium dimensions', !empty($freeAnalytics['dimensions']['browser']) || !empty($freeAnalytics['dimensions']['city']), $freeAnalytics['dimensions']);
    $suite->assertFalse('analytics: free plan gate closed for starter dimensions', !empty($freeAnalytics['plan_gates']['starter_dimensions']), $freeAnalytics['plan_gates']);

    $csv = ExportService::buildCsv($site, $plan, $yesterday, $today);
    $suite->assertContains('export: CSV has header row', 'tanggal', $csv);
    $suite->assertContains('export: CSV includes analysed date', $yesterday, $csv);
    $suite->assertContains('export: CSV filename mentions domain', 'analytics.example.test', ExportService::buildFilename('analytics.example.test', $yesterday, $today, 'csv'));

    $xlsx = ExportService::buildXlsxBytes($site, $plan, $yesterday, $today);
    $suite->assertSame('export: XLSX is a ZIP container', "PK\x03\x04", substr($xlsx, 0, 4));
    $suite->assertContains('export: XLSX embeds workbook sheet', 'xl/worksheets/sheet1.xml', $xlsx);
}

// ---------------------------------------------------------------------------
// 6. Billing webhook (HMAC + idempotency) and payment logs
// ---------------------------------------------------------------------------
if ($shouldRun('billing')) {
    $suite->startGroup('billing');

    $reg = AuthService::register('Billing Owner', 'billing.owner@example.test', 'SecretFrom2026!');
    $userId = (int) ($reg['user_id'] ?? 0);
    $secret = (string) Config::get('app.billing_webhook_secret');
    $body = ['event' => 'payment.paid', 'reference_id' => 'SUITE-INV-001', 'user_id' => $userId, 'plan_code' => 'starter', 'amount' => 25000, 'payment_method' => 'suite_gateway'];
    $raw = json_encode($body);
    $goodSig = hash_hmac('sha256', (string) $raw, $secret);

    $suite->assertThrows('billing: webhook rejects missing signature', \RuntimeException::class, static fn() => BillingService::processBillingWebhook($body, (string) $raw, '', ''));
    $suite->assertThrows('billing: webhook rejects invalid signature', \RuntimeException::class, static fn() => BillingService::processBillingWebhook($body, (string) $raw, str_repeat('a', 64), ''));
    $suite->assertThrows('billing: webhook rejects shared secret when disabled', \RuntimeException::class, static fn() => BillingService::processBillingWebhook($body, (string) $raw, '', 'wrong-secret'));

    $first = BillingService::processBillingWebhook($body, (string) $raw, $goodSig, '');
    $suite->assertFalse('billing: first delivery is not a replay', (bool) $first['idempotent_replay'], $first);
    $suite->assertSame('billing: payment logged as paid', 'paid', (string) Database::fetchValue('SELECT status FROM payment_logs WHERE reference_id = ?', ['SUITE-INV-001']));
    $suite->assertSame('billing: subscription upgraded to starter', 'starter', SubscriptionService::ensureUserBilling($userId)['plan']['code']);

    $replay = BillingService::processBillingWebhook($body, (string) $raw, $goodSig, '');
    $suite->assertTrue('billing: replay detected as idempotent', (bool) $replay['idempotent_replay'], $replay);
    $suite->assertSame('billing: replay creates no duplicate payment row', 1, (int) Database::fetchValue('SELECT COUNT(*) FROM payment_logs WHERE reference_id = ?', ['SUITE-INV-001']));

    $renewal = ['event' => 'subscription.renewed', 'reference_id' => 'SUITE-INV-002', 'user_id' => $userId, 'plan_code' => 'starter'];
    $renewRaw = json_encode($renewal);
    $renewRes = BillingService::processBillingWebhook($renewal, (string) $renewRaw, 'sha256=' . hash_hmac('sha256', (string) $renewRaw, $secret), '');
    $suite->assertFalse('billing: "sha256=" signature prefix accepted', (bool) $renewRes['idempotent_replay'], $renewRes);

    $suite->assertThrows('billing: missing reference id rejected', \InvalidArgumentException::class, static function () use ($secret): void {
        $bad = ['event' => 'payment.paid', 'user_id' => 1];
        BillingService::processBillingWebhook($bad, (string) json_encode($bad), hash_hmac('sha256', (string) json_encode($bad), $secret), '');
    });
    $suite->assertThrows('billing: unknown customer rejected', \InvalidArgumentException::class, static function () use ($secret): void {
        $bad = ['event' => 'payment.paid', 'reference_id' => 'SUITE-INV-003', 'email' => 'nobody@example.test'];
        BillingService::processBillingWebhook($bad, (string) json_encode($bad), hash_hmac('sha256', (string) json_encode($bad), $secret), '');
    });
    $suite->assertThrows('billing: invalid plan rejected', \InvalidArgumentException::class, static function () use ($secret, $userId): void {
        $bad = ['event' => 'payment.paid', 'reference_id' => 'SUITE-INV-004', 'user_id' => $userId, 'plan_code' => 'ultimate'];
        BillingService::processBillingWebhook($bad, (string) json_encode($bad), hash_hmac('sha256', (string) json_encode($bad), $secret), '');
    });

    $suite->assertThrows('billing: webhook config requires premium plan', \DomainException::class, static fn() => BillingService::updateWebhookConfig($userId, 'starter', 'https://example.com/hook', 'x'));
    $suite->assertThrows('billing: webhook config blocks SSRF targets', \InvalidArgumentException::class, static fn() => BillingService::updateWebhookConfig($userId, 'premium', 'http://127.0.0.1:9000/hook', 'x'));
    $suite->assertThrows('billing: team invites require premium plan', \DomainException::class, static fn() => BillingService::inviteTeamMember($userId, 'starter', 'member@example.test', 'viewer'));
}

// ---------------------------------------------------------------------------
// 6b. Gated plan changes: payment-required upgrades, one-time trial, downgrades
// ---------------------------------------------------------------------------
if ($shouldRun('billing_gate')) {
    $suite->startGroup('billing_gate');

    // Admin actor for the payment verification path (used by /admin/payments).
    $adminActor = (int) (AuthService::register('Gate Admin', 'gate.admin@example.test', 'SecretFrom2026!')['user_id'] ?? 0);
    Database::execute('UPDATE users SET is_admin = 1 WHERE id = ?', [$adminActor]);
    $suite->assertTrue('gate: admin actor available for payment verification', $adminActor > 0);

    $gateUser = (int) (AuthService::register('Gate Tenant', 'gate.tenant@example.test', 'SecretFrom2026!')['user_id'] ?? 0);
    $suite->assertTrue('gate: tenant registered on free plan', $gateUser > 0
        && SubscriptionService::ensureUserBilling($gateUser)['plan']['code'] === 'free');
    $suite->assertSame('gate: self-service switch is off by default', '0', SettingsService::get('billing.self_service_upgrade', 'missing'));
    $suite->assertTrue('gate: fresh account is offered one trial', SubscriptionService::trialAvailable($gateUser));
    $suite->assertTrue('gate: trial length is bounded (1-30 days)', SubscriptionService::trialDays() >= 1 && SubscriptionService::trialDays() <= 30, SubscriptionService::trialDays());

    // --- Upgrade without a payment must never activate the plan ---------------
    $blocked = SubscriptionService::requestPlanChange($gateUser, 'premium');
    $suite->assertSame('gate: upgrade without payment returns payment_required', 'payment_required', $blocked['mode']);
    $suite->assertTrue('gate: blocked upgrade flags payment_required', (bool) $blocked['payment_required']);
    $suite->assertFalse('gate: blocked upgrade reports no change', (bool) $blocked['changed']);
    $suite->assertSame('gate: blocked upgrade keeps the free plan', 'free', SubscriptionService::ensureUserBilling($gateUser)['plan']['code']);
    $suite->assertSame('gate: blocked upgrade writes no payment row', 0, (int) Database::fetchValue('SELECT COUNT(*) FROM payment_logs WHERE user_id = ?', [$gateUser]));
    $suite->assertSame('gate: blocked upgrade is audited', 1, (int) Database::fetchValue(
        "SELECT COUNT(*) FROM audit_logs WHERE user_id = ? AND action = 'subscription.upgrade_requires_payment'", [$gateUser]
    ));
    $suite->assertSame('gate: unknown plan is rejected', 'x', (static function () use ($gateUser): string {
        try {
            SubscriptionService::requestPlanChange($gateUser, 'ultimate');
        } catch (\InvalidArgumentException) {
            return 'x';
        }
        return 'no-exception';
    })());

    // --- A pending invoice is surfaced but still does not activate -----------
    $now = Database::nowUtc();
    Database::execute(
        "INSERT INTO payment_logs (user_id, amount, plan_code, payment_method, reference_id, status, notes, created_at)
         VALUES (?, ?, 'premium', 'manual_bca', 'GATE-PENDING-1', 'pending', 'menunggu verifikasi', ?)",
        [$gateUser, 100000, $now]
    );
    $withPending = SubscriptionService::requestPlanChange($gateUser, 'premium');
    $suite->assertSame('gate: pending invoice reference is surfaced', 'GATE-PENDING-1', (string) ($withPending['pending_payment']['reference_id'] ?? ''));
    $suite->assertSame('gate: pending invoice still does not activate', 'payment_required', $withPending['mode']);
    $suite->assertSame('gate: pending invoice keeps the free plan', 'free', SubscriptionService::ensureUserBilling($gateUser)['plan']['code']);

    // --- Activation only through payment_logs (admin verification) -----------
    $paymentId = (int) Database::fetchValue('SELECT id FROM payment_logs WHERE reference_id = ?', ['GATE-PENDING-1']);
    $verify = AdminService::setPaymentStatus($adminActor, $paymentId, 'paid');
    $suite->assertTrue('gate: admin marks the invoice as paid', (bool) ($verify['ok'] ?? false), $verify);
    $suite->assertSame('gate: verified payment activates the plan', 'premium', SubscriptionService::ensureUserBilling($gateUser)['plan']['code']);
    $suite->assertSame('gate: invoice stored as paid', 'paid', (string) Database::fetchValue('SELECT status FROM payment_logs WHERE id = ?', [$paymentId]));

    // --- Downgrades stay instant and never need a payment --------------------
    $down = SubscriptionService::requestPlanChange($gateUser, 'starter');
    $suite->assertSame('gate: downgrade applies immediately', 'downgrade', $down['mode']);
    $suite->assertSame('gate: downgrade lands on starter', 'starter', SubscriptionService::ensureUserBilling($gateUser)['plan']['code']);
    $suite->assertSame('gate: downgrade is audited', 1, (int) Database::fetchValue(
        "SELECT COUNT(*) FROM audit_logs WHERE user_id = ? AND action = 'subscription.plan_downgraded'", [$gateUser]
    ));
    $suite->assertSame('gate: free plan is reachable without payment', 'downgrade', SubscriptionService::requestPlanChange($gateUser, 'free')['mode']);
    $suite->assertSame('gate: tenant is back on free', 'free', SubscriptionService::ensureUserBilling($gateUser)['plan']['code']);
    $suite->assertSame('gate: same plan on free is a no-op', 'already_active', SubscriptionService::requestPlanChange($gateUser, 'free')['mode']);

    // --- One-time trial ------------------------------------------------------
    $trialUser = (int) (AuthService::register('Trial Tenant', 'trial.tenant@example.test', 'SecretFrom2026!')['user_id'] ?? 0);
    $trial = SubscriptionService::requestPlanChange($trialUser, 'starter', true);
    $suite->assertSame('gate: first trial starts', 'trial', $trial['mode']);
    $suite->assertSame('gate: trial subscription status stored', 'trial', (string) (SubscriptionService::ensureUserBilling($trialUser)['subscription']['status'] ?? ''));
    $suite->assertTrue('gate: trial date is recorded on the user', SubscriptionService::trialUsedAt($trialUser) !== null);
    $suite->assertFalse('gate: trial is consumed', (bool) $trial['trial_available']);
    $trialEnd = (string) (SubscriptionService::ensureUserBilling($trialUser)['subscription']['current_period_end'] ?? '');
    $trialEndDays = (int) round(((strtotime($trialEnd . ' UTC') ?: 0) - time()) / 86400);
    $suite->assertTrue('gate: trial period equals the configured length', abs($trialEndDays - SubscriptionService::trialDays()) <= 1, [$trialEndDays, SubscriptionService::trialDays()]);
    $suite->assertThrows('gate: second trial is refused', \DomainException::class, static fn() => SubscriptionService::requestPlanChange($trialUser, 'premium', true));
    $suite->assertSame('gate: upgrade after the trial still needs payment', 'payment_required', SubscriptionService::requestPlanChange($trialUser, 'premium')['mode']);
    $suite->assertSame('gate: trial tenant cannot double-start', 'starter', SubscriptionService::ensureUserBilling($trialUser)['plan']['code']);
    // Trial Starter -> Premium tidak boleh jadi "downgrade gratis" 30 hari.
    $suite->assertSame('gate: switching to another paid plan during a trial needs payment', 'payment_required', SubscriptionService::requestPlanChange($trialUser, 'premium')['mode']);
    $trialDowngradeUser = (int) (AuthService::register('Trial Downgrader', 'trial.downgrader@example.test', 'SecretFrom2026!')['user_id'] ?? 0);
    SubscriptionService::requestPlanChange($trialDowngradeUser, 'premium', true);
    $suite->assertSame('gate: trial -> free cancellation stays instant', 'downgrade', SubscriptionService::requestPlanChange($trialDowngradeUser, 'free')['mode']);

    // Registering directly on a paid plan consumes the single trial.
    $regPaid = (int) (AuthService::register('Trial At Signup', 'trial.signup@example.test', 'SecretFrom2026!', 'premium')['user_id'] ?? 0);
    $suite->assertSame('gate: signup on a paid plan consumes the trial', 'premium', SubscriptionService::ensureUserBilling($regPaid)['plan']['code']);
    $suite->assertTrue('gate: signup trial is recorded', SubscriptionService::trialUsedAt($regPaid) !== null);
    $suite->assertThrows('gate: signup trial cannot be reused', \DomainException::class, static fn() => SubscriptionService::requestPlanChange($regPaid, 'starter', true));

    // --- Operator switch: billing.self_service_upgrade -----------------------
    SettingsService::save(['billing.self_service_upgrade' => '1'], $adminActor);
    $suite->assertTrue('gate: operator switch is readable', SubscriptionService::selfServiceUpgradeAllowed());
    $selfServiceUser = (int) (AuthService::register('Self Service', 'self.service@example.test', 'SecretFrom2026!')['user_id'] ?? 0);
    $direct = SubscriptionService::requestPlanChange($selfServiceUser, 'premium');
    $suite->assertSame('gate: self-service switch activates immediately', 'self_service', $direct['mode']);
    $suite->assertSame('gate: self-service upgrade applied', 'premium', SubscriptionService::ensureUserBilling($selfServiceUser)['plan']['code']);
    $suite->assertSame('gate: self-service upgrade is audited', 1, (int) Database::fetchValue(
        "SELECT COUNT(*) FROM audit_logs WHERE user_id = ? AND action = 'subscription.self_service_activated'", [$selfServiceUser]
    ));
    SettingsService::save(['billing.self_service_upgrade' => '0'], $adminActor);
    $gateRestoredUser = (int) (AuthService::register('Gate Restored', 'gate.restored@example.test', 'SecretFrom2026!')['user_id'] ?? 0);
    $suite->assertSame('gate: turning the switch off restores payment gating', 'payment_required', SubscriptionService::requestPlanChange($gateRestoredUser, 'premium')['mode']);

    // --- Trial can be disabled by the operator -------------------------------
    SettingsService::save(['billing.trial_enabled' => '0'], $adminActor);
    $noTrialUser = (int) (AuthService::register('No Trial', 'no.trial@example.test', 'SecretFrom2026!')['user_id'] ?? 0);
    $suite->assertFalse('gate: operator can disable trials', SubscriptionService::trialAvailable($noTrialUser));
    $suite->assertThrows('gate: disabled trial is refused', \DomainException::class, static fn() => SubscriptionService::requestPlanChange($noTrialUser, 'starter', true));
    $signupNoTrial = (int) (AuthService::register('No Trial Signup', 'no.trial.signup@example.test', 'SecretFrom2026!', 'premium')['user_id'] ?? 0);
    $suite->assertSame('gate: signup falls back to free when trials are off', 'free', SubscriptionService::ensureUserBilling($signupNoTrial)['plan']['code']);
    SettingsService::save(['billing.trial_enabled' => '1'], $adminActor);

    // --- Tenant API never trusts a client supplied status -------------------
    $apiSource = (string) file_get_contents($rootDir . '/public/api/billing.php');
    $suite->assertFalse('gate: api stops reading plan status from the client', str_contains($apiSource, "\$body['status']"));
    $suite->assertContains('gate: api routes plan changes through the gate', 'requestPlanChange', $apiSource);
    $suite->assertContains('gate: api answers PAYMENT_REQUIRED for gated upgrades', "'PAYMENT_REQUIRED'", $apiSource);
    $suite->assertContains('gate: tenant api cannot self-verify payments', "'Payments are verified by an admin or the gateway webhook.'", $apiSource);
    $viewSource = (string) file_get_contents($rootDir . '/src/Views/dashboard/billing.php');
    $suite->assertFalse('gate: billing view has no tenant verify button', str_contains($viewSource, 'verify-pay-btn'));
    $suite->assertContains('gate: billing view explains the activation policy', 'How plan activation works', $viewSource);
    $registerSource = (string) file_get_contents($rootDir . '/src/Views/auth/register.php');
    $suite->assertContains('gate: signup copy reflects the configured trial length', ':days-day free trial', $registerSource);
    $suite->assertContains('gate: signup copy states the trial is one-time', 'once per account', $registerSource);
    $suite->assertContains('gate: signup honours billing.trial_enabled', 'billing.trial_enabled', (string) file_get_contents($rootDir . '/public/index.php'));

    // Instalasi lama: skrip upgrade manual harus sejalan dengan skema & migrasi.
    $upgradeSql = (string) file_get_contents($rootDir . '/database/upgrade_fase13.sql');
    $suite->assertContains('gate: manual upgrade script adds the trial column', 'ADD COLUMN `trial_used_at` DATETIME NULL', $upgradeSql);
    $suite->assertContains('gate: upgrade script documents the duplicate-column case', '1060', $upgradeSql);
    $suite->assertContains('gate: migration version bumped for the trial column', 'public const VERSION = 5;', (string) file_get_contents($rootDir . '/src/Core/Migrations.php'));
    $suite->assertContains('gate: README explains re-importing database.sql is not an upgrade', 'bukan** skrip upgrade', (string) file_get_contents($rootDir . '/README.md'));

    // Kembalikan jumlah superadmin agar grup 'admin' (guard rail anti lock-out) tetap valid.
    Database::execute('UPDATE users SET is_admin = 0 WHERE id = ?', [$adminActor]);
    $suite->assertSame('gate: admin actor demoted after the payment tests', 0, (int) Database::fetchValue('SELECT is_admin FROM users WHERE id = ?', [$adminActor]));
}

// ---------------------------------------------------------------------------
// 7. Monitoring: uptime classification, incidents & alert cooldown
// ---------------------------------------------------------------------------
if ($shouldRun('monitoring')) {
    $suite->startGroup('monitoring');

    $suite->assertSame('uptime: 200 fast -> up', 'up', UptimeService::classifyProbeResult(200, 120));
    $suite->assertSame('uptime: 301 fast -> up', 'up', UptimeService::classifyProbeResult(301, 300));
    $suite->assertSame('uptime: slow 200 -> degraded', 'degraded', UptimeService::classifyProbeResult(200, 2500));
    $suite->assertSame('uptime: custom threshold honoured', 'degraded', UptimeService::classifyProbeResult(200, 900, 500));
    $suite->assertSame('uptime: 500 -> down', 'down', UptimeService::classifyProbeResult(500, 50));
    $suite->assertSame('uptime: 404 -> down', 'down', UptimeService::classifyProbeResult(404, 50));
    $suite->assertSame('uptime: connection failure -> down', 'down', UptimeService::classifyProbeResult(0, 0));

    $reg = AuthService::register('Monitor Owner', 'monitor.owner@example.test', 'SecretFrom2026!', 'premium');
    $userId = (int) ($reg['user_id'] ?? 0);
    $site = SiteService::createSite($userId, ['name' => 'Monitor Site', 'domain' => 'monitor.example.test'], $userId);
    $siteId = (int) $site['id'];

    // Deterministic failure path: loopback is blocked by the SSRF guard, so the probe fails fast.
    Config::set('security.allow_private_probes_for_tests', false);
    Database::execute('UPDATE sites SET uptime_enabled = 1, uptime_url = ?, uptime_fail_threshold = 2 WHERE id = ?', ['http://127.0.0.1:9/', $siteId]);
    $plan = Config::plan('premium');

    $reload = fn(): array => Database::fetchOne('SELECT * FROM sites WHERE id = ?', [$siteId]);
    $p1 = UptimeService::probeSite($reload(), $plan, false);
    $suite->assertSame('uptime: first failure below threshold', 'pending_threshold', $p1['incident_state']);
    $suite->assertSame('uptime: SSRF rejection counted as down', 'down', $p1['status']);
    $suite->assertSame('uptime: no HTTP code on blocked probe', 0, $p1['http_code']);
    $p2 = UptimeService::probeSite($reload(), $plan, false);
    $suite->assertSame('uptime: incident opens at threshold', 'down_opened', $p2['incident_state']);
    $suite->assertTrue('uptime: down alert dispatched', (bool) $p2['alert_triggered']);
    $p3 = UptimeService::probeSite($reload(), $plan, false);
    $suite->assertFalse('uptime: cooldown suppresses duplicate alert', (bool) $p3['alert_triggered']);
    $suite->assertSame('uptime: incident stays open while down', 'down_open', $p3['incident_state']);

    $summary = UptimeService::getSiteUptimeSummary($siteId, 30);
    $suite->assertSame('uptime: summary reports down status', 'down', $summary['current_status']);
    $suite->assertSame('uptime: open incident surfaced', 1, (int) ($summary['open_incident']['consecutive_failures'] ?? 0) >= 1 ? 1 : 0);
    $suite->assertTrue('uptime: latency series recorded', count($summary['checks']) >= 3, count($summary['checks']));
    $suite->assertTrue('uptime: notification persisted', (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE site_id = ? AND type = 'uptime_down'", [$siteId]) >= 1);

    // Recovery path is simulated by inserting an "up" check, mirroring a healthy cron probe.
    Database::execute('UPDATE sites SET uptime_url = ? WHERE id = ?', ['https://monitor.example.test/', $siteId]);
    Database::execute("INSERT INTO uptime_checks (site_id, status, http_code, latency_ms, error_message, checked_at) VALUES (?, 'up', 200, 180, NULL, ?)", [$siteId, Database::nowUtc()]);
    Database::execute('UPDATE uptime_incidents SET resolved_at = ?, is_open = 0 WHERE site_id = ? AND is_open = 1', [Database::nowUtc(), $siteId]);
    $recovered = UptimeService::getSiteUptimeSummary($siteId, 30);
    $suite->assertTrue('uptime: resolved incident retained in history', count($recovered['incidents']) >= 1 && $recovered['incidents'][0]['resolved_at'] !== null);
    $suite->assertTrue('uptime: uptime percentage within bounds', $recovered['uptime_pct'] >= 0 && $recovered['uptime_pct'] <= 100, $recovered['uptime_pct']);

    Cache::clearNamespace('alert_cd');
    $suite->assertTrue('alerts: first cooldown slot acquired', AlertService::acquireCooldownSlot($userId, $siteId, 'uptime_down', 30));
    $suite->assertFalse('alerts: second attempt inside cooldown blocked', AlertService::acquireCooldownSlot($userId, $siteId, 'uptime_down', 30));
    $suite->assertTrue('alerts: different alert type has its own slot', AlertService::acquireCooldownSlot($userId, $siteId, 'ssl_expiry', 30));
    Cache::clearNamespace('alert_cd');

    $webhookAttempt = AlertService::sendWebhook($userId, 'uptime.down', ['site_id' => $siteId]);
    $suite->assertFalse('alerts: webhook sender skips unconfigured tenants', (bool) ($webhookAttempt['sent'] ?? false), $webhookAttempt);
}

// ---------------------------------------------------------------------------
// 8. SEO analyzer + security header grading (pure functions)
// ---------------------------------------------------------------------------
if ($shouldRun('audits')) {
    $suite->startGroup('audits');

    $richHtml = '<html><head><title>Warung Kopi Lampung — Kopi Robusta Asli Pesisir</title>'
        . '<meta name="description" content="Warung Kopi Lampung menyajikan kopi robusta asli pesisir Lampung, diseduh manual setiap pagi oleh barista lokal.">'
        . '<link rel="canonical" href="https://warungkopi.example.id/">'
        . '<meta property="og:title" content="Warung Kopi Lampung">'
        . '<meta property="og:description" content="Kopi robusta asli Lampung"></head>'
        . '<body><h1>Warung Kopi Lampung</h1><p>Kopi robusta pilihan.</p></body></html>';
    $rich = SeoAuditService::analyzeHtml($richHtml, 200, ['content-type' => 'text/html'], true, "User-agent: *\nAllow: /", true, 180);
    $suite->assertTrue('seo: rich page scores >= 80', $rich['score'] >= 80, $rich['score']);
    $suite->assertTrue('seo: title detected', str_contains($rich['title'], 'Warung Kopi'), $rich['title']);
    $suite->assertTrue('seo: canonical detected', $rich['has_canonical']);
    $suite->assertTrue('seo: open graph detected', !empty($rich['open_graph']));
    $suite->assertSame('seo: single h1 counted', 1, $rich['h1_count']);
    $suite->assertTrue('seo: noindex false for healthy page', $rich['noindex'] === false);

    $bare = SeoAuditService::analyzeHtml('<html><head><title>x</title></head><body><div>nope</div></body></html>', 200, [], false, '', false, 400, [['path' => '/rusak', 'hits' => 42]]);
    $suite->assertTrue('seo: bare page scores below threshold', $bare['score'] < $rich['score'], [$bare['score'], $rich['score']]);
    $suite->assertTrue('seo: missing signals become issues', count($bare['issues']) >= 4, count($bare['issues']));
    $suite->assertSame('seo: zero h1 detected', 0, $bare['h1_count']);
    $suite->assertTrue('seo: 404 traffic issue included', in_array('TRAFFIC_404_HIGH', array_column($bare['issues'], 'code'), true), array_column($bare['issues'], 'code'));

    $noindex = SeoAuditService::analyzeHtml('<html><head><title>Hidden</title><meta name="robots" content="noindex,nofollow"><link rel="canonical" href="https://x.test/"></head><body><h1>a</h1><h1>b</h1></body></html>', 200, [], true, '', true, 100);
    $suite->assertTrue('seo: noindex flag detected', $noindex['noindex'] === true);
    $suite->assertSame('seo: duplicate h1 counted', 2, $noindex['h1_count']);
    $suite->assertTrue('seo: noindex raises an issue', in_array('NOINDEX_DETECTED', array_column($noindex['issues'], 'code'), true), array_column($noindex['issues'], 'code'));

    $goodHeaders = [
        'strict-transport-security' => 'max-age=31536000; includeSubDomains',
        'content-security-policy' => "default-src 'self'",
        'x-content-type-options' => 'nosniff',
        'x-frame-options' => 'SAMEORIGIN',
        'referrer-policy' => 'strict-origin-when-cross-origin',
        'permissions-policy' => 'geolocation=()',
    ];
    $tls = ['ok' => true, 'days_remaining' => 120, 'expires_at' => gmdate('Y-m-d H:i:s', time() + (120 * 86400))];
    $good = SecurityAuditService::evaluateHeaders($goodHeaders, true, $tls, false);
    $suite->assertTrue('security: full header set scores high', $good['score'] >= 85, [$good['score'], $good['grade']]);
    $suite->assertContains('security: grade A family for hardened host', 'A', (string) $good['grade']);
    $suite->assertTrue('security: no recommendations for hardened host', count($good['recommendations']) === 0, $good['recommendations']);

    $bad = SecurityAuditService::evaluateHeaders([], false, null, false);
    $suite->assertTrue('security: empty headers score low', $bad['score'] < $good['score'], [$bad['score'], $bad['grade']]);
    $suite->assertTrue('security: recommendations emitted for every gap', count($bad['recommendations']) >= 5, count($bad['recommendations']));
    $suite->assertTrue('security: grade drops to F for unhardened host', str_starts_with((string) $bad['grade'], 'F'), $bad['grade']);

    $suite->assertSame('security: score 100 -> A', 'A', SecurityAuditService::scoreToGrade(100));
    $suite->assertSame('security: score 85 -> B', 'B', SecurityAuditService::scoreToGrade(85));
    $suite->assertSame('security: score 70 -> C', 'C', SecurityAuditService::scoreToGrade(70));
    $suite->assertSame('security: score 55 -> D', 'D', SecurityAuditService::scoreToGrade(55));
    $suite->assertSame('security: score 0 -> F', 'F', SecurityAuditService::scoreToGrade(0));
}

// ---------------------------------------------------------------------------
// 9. Settings & team (seats, roles, audit trail)
// ---------------------------------------------------------------------------
if ($shouldRun('settings')) {
    $suite->startGroup('settings');

    $reg = AuthService::register('Settings Owner', 'settings.owner@example.test', 'SecretFrom2026!', 'premium');
    $userId = (int) ($reg['user_id'] ?? 0);
    $planCode = 'premium';

    $member = BillingService::inviteTeamMember($userId, $planCode, 'viewer1@example.test', 'viewer');
    $suite->assertSame('team: member invited as viewer', 'viewer', (string) $member['role']);
    $suite->assertSame('team: invitation starts pending', 'pending', (string) $member['status']);
    $suite->assertThrows('team: duplicate invite rejected', \InvalidArgumentException::class, static fn() => BillingService::inviteTeamMember($userId, 'premium', 'viewer1@example.test', 'viewer'));
    $suite->assertThrows('team: invalid role rejected', \InvalidArgumentException::class, static fn() => BillingService::inviteTeamMember($userId, 'premium', 'viewer2@example.test', 'superadmin'));

    $members = BillingService::listTeamMembers($userId);
    $suite->assertSame('team: member listed', 1, count($members));

    // Team seat cap comes from the plan definition (premium: 5 seats).
    $invited = 1;
    try {
        for ($i = 2; $i <= 10; $i++) {
            BillingService::inviteTeamMember($userId, 'premium', 'seat' . $i . '@example.test', 'viewer');
            $invited++;
        }
    } catch (\Throwable) {
        // expected once the seat cap is reached
    }
    $suite->assertTrue('team: premium seat cap enforced', $invited < 10, $invited);

    BillingService::revokeTeamMember($userId, (int) $member['id']);
    $suite->assertSame('team: revoked member removed from active list', count(array_filter(
        BillingService::listTeamMembers($userId),
        static fn(array $m): bool => (int) $m['id'] === (int) $member['id'] && $m['status'] === 'active'
    )), 0);

    $logs = BillingService::getAuditLogs($userId, 50);
    $actions = array_column($logs, 'action');
    $suite->assertTrue('settings: audit log captures team invite', in_array('team.member_invited', $actions, true), $actions);
}

// ---------------------------------------------------------------------------
// 10. Superadmin back-office (users.is_admin, guard rails, audit trail)
// ---------------------------------------------------------------------------
if ($shouldRun('admin')) {
    $suite->startGroup('admin');

    // Fixtures: satu akun superadmin + dua tenant biasa.
    $adminReg = AuthService::register('Admin Fixture', 'admin.fixture@example.test', 'SecretFrom2026!', 'premium');
    $adminId = (int) ($adminReg['user_id'] ?? 0);
    $suite->assertTrue('admin: akun baru default is_admin = 0', (int) Database::fetchValue('SELECT is_admin FROM users WHERE id = ?', [$adminId]) === 0);
    $suite->assertSame('admin: promote ke superadmin', ['ok' => true], AdminService::setUserAdmin($adminId, $adminId, true));
    $suite->assertTrue('admin: isAdmin() mengenali superadmin', AuthService::isAdmin(Database::fetchOne('SELECT * FROM users WHERE id = ?', [$adminId])));

    $ownerReg = AuthService::register('Tenant Biasa', 'tenant.biasa@example.test', 'SecretFrom2026!', 'premium');
    $tenantId = (int) ($ownerReg['user_id'] ?? 0);
    $suite->assertFalse('admin: tenant biasa bukan superadmin', AdminService::isAdmin(Database::fetchOne('SELECT * FROM users WHERE id = ?', [$tenantId])));

    $site = SiteService::createSite($tenantId, ['name' => 'Tenant Site', 'domain' => 'tenant-admin.example.test'], $tenantId);
    $siteId = (int) ($site['id'] ?? $site['site']['id'] ?? 0);
    $suite->assertTrue('admin: fixture domain dibuat', $siteId > 0, $site);

    // Overview
    $overview = AdminService::overview();
    foreach (['users_total', 'users_active', 'users_suspended', 'sites_total', 'sites_active', 'sites_locked',
                 'pageviews_today', 'pageviews_7d', 'plan_counts', 'revenue_month', 'payments_pending',
                 'incidents_open', 'checks_24h', 'audits_24h', 'share_links_active', 'cron'] as $key) {
        $suite->assertTrue('admin: overview memiliki kunci ' . $key, array_key_exists($key, $overview), array_keys($overview));
    }
    $suite->assertTrue('admin: overview menghitung tenant', (int) $overview['users_total'] >= 2, $overview['users_total']);
    $suite->assertTrue('admin: distribusi paket memuat ketiga paket', count($overview['plan_counts']) >= 3, $overview['plan_counts']);

    // Pencarian & filter daftar tenant
    $found = AdminService::listUsers(['q' => 'tenant.biasa']);
    $suite->assertSame('admin: pencarian email menemukan 1 tenant', 1, (int) $found['total']);
    $suite->assertSame('admin: hasil pencarian berisi tenant yang tepat', 'tenant.biasa@example.test', (string) $found['rows'][0]['email']);
    $byPlan = AdminService::listUsers(['plan' => 'premium']);
    $suite->assertTrue('admin: filter paket hanya mengembalikan premium', array_reduce(
        $byPlan['rows'],
        static fn(bool $carry, array $row): bool => $carry && $row['plan_code'] === 'premium',
        true
    ), array_column($byPlan['rows'], 'plan_code'));
    $paged = AdminService::listUsers(['page' => 2]);
    $suite->assertSame('admin: paginasi memakai ukuran halaman tetap', AdminService::PAGE_SIZE, (int) $paged['per_page']);
    $suite->assertTrue('admin: nomor halaman tidak melebihi total halaman', (int) $paged['page'] <= (int) $paged['pages'], [$paged['page'], $paged['pages']]);
    $suite->assertTrue('admin: pencarian tetap mengembalikan hasil', (int) $found['total'] >= 1, (int) $found['total']);

    // Detail tenant
    $detail = AdminService::getUser($tenantId);
    $suite->assertTrue('admin: detail tenant memuat langganan & domain', is_array($detail) && isset($detail['subscription'], $detail['sites'], $detail['audit']), is_array($detail));
    $suite->assertSame('admin: detail tenant menampilkan domain miliknya', 1, count(array_filter(
        $detail['sites'],
        static fn(array $s): bool => (int) $s['id'] === $siteId
    )));
    $suite->assertSame('admin: detail tenant tak dikenal -> null', null, AdminService::getUser(999999));

    // Kunci / buka domain
    $suite->assertSame('admin: lock domain dengan alasan', ['ok' => true], AdminService::setSiteLock($adminId, $siteId, true, 'abuse report'));
    $lockedRow = Database::fetchOne('SELECT is_active, is_locked, archive_reason FROM sites WHERE id = ?', [$siteId]);
    $suite->assertSame('admin: domain terkunci tidak aktif', [0, 1], [(int) $lockedRow['is_active'], (int) $lockedRow['is_locked']]);
    $suite->assertContains('admin: alasan penguncian tersimpan', 'abuse report', (string) $lockedRow['archive_reason']);
    $suite->assertSame('admin: filter domain terkunci menemukan domain', 1, count(array_filter(
        AdminService::listSites(['status' => 'locked', 'q' => 'tenant-admin'])['rows'],
        static fn(array $row): bool => (int) $row['id'] === $siteId
    )));
    $suite->assertSame('admin: unlock domain', ['ok' => true], AdminService::setSiteLock($adminId, $siteId, false));
    $unlockedRow = Database::fetchOne('SELECT is_active, is_locked, archive_reason FROM sites WHERE id = ?', [$siteId]);
    $suite->assertSame('admin: domain aktif kembali tanpa alasan arsip', [1, 0, null], [(int) $unlockedRow['is_active'], (int) $unlockedRow['is_locked'], $unlockedRow['archive_reason']]);
    $suite->assertTrue('admin: lock domain tak dikenal ditolak', AdminService::setSiteLock($adminId, 999999, true)['ok'] === false);
    $suite->assertTrue('admin: alasan kepanjangan ditolak', AdminService::setSiteLock($adminId, $siteId, true, str_repeat('x', 200))['ok'] === false);

    // Ubah paket
    $suite->assertTrue('admin: paket tak dikenal ditolak', AdminService::setUserPlan($adminId, $tenantId, 'enterprise')['ok'] === false);
    $suite->assertSame('admin: ubah paket ke free', ['ok' => true], AdminService::setUserPlan($adminId, $tenantId, 'free'));
    $suite->assertSame('admin: users.plan_code ikut berubah', 'free', (string) Database::fetchValue('SELECT plan_code FROM users WHERE id = ?', [$tenantId]));
    $suite->assertSame('admin: subscriptions.plan_code ikut berubah', 'free', (string) Database::fetchValue('SELECT plan_code FROM subscriptions WHERE user_id = ?', [$tenantId]));
    AdminService::setUserPlan($adminId, $tenantId, 'premium');

    // Tangguhkan akun: login ditolak, API key dicabut, jejak audit tercatat
    $apiKey = BillingService::createApiKey($tenantId, 'premium', 'Kunci Tenant');
    $keyRowBefore = Database::fetchOne('SELECT revoked_at FROM api_keys WHERE id = ?', [(int) $apiKey['id']]);
    $suite->assertSame('admin: API key aktif sebelum suspend', null, $keyRowBefore['revoked_at']);
    $suite->assertSame('admin: suspend tenant', ['ok' => true], AdminService::setUserStatus($adminId, $tenantId, 'suspended'));
    $suite->assertSame('admin: status tersimpan suspended', 'suspended', (string) Database::fetchValue('SELECT status FROM users WHERE id = ?', [$tenantId]));
    $suite->assertTrue('admin: suspend mencabut seluruh API key', Database::fetchOne('SELECT revoked_at FROM api_keys WHERE id = ?', [(int) $apiKey['id']])['revoked_at'] !== null);
    $loginAttempt = AuthService::login('tenant.biasa@example.test', 'SecretFrom2026!');
    $suite->assertFalse('admin: login akun ditangguhkan ditolak', (bool) $loginAttempt['ok']);
    $suspendedMessage = (string) ($loginAttempt['error'] ?? '');
    $suite->assertTrue(
        'admin: pesan penangguhan informatif',
        str_contains($suspendedMessage, 'suspended') || str_contains($suspendedMessage, 'dinonaktifkan'),
        $suspendedMessage
    );
    $suite->assertTrue('admin: status tak dikenal ditolak', AdminService::setUserStatus($adminId, $tenantId, 'deleted')['ok'] === false);
    $suite->assertSame('admin: aktifkan kembali tenant', ['ok' => true], AdminService::setUserStatus($adminId, $tenantId, 'active'));

    // Guard rail anti lock-out
    $selfSuspend = AdminService::setUserStatus($adminId, $adminId, 'suspended');
    $suite->assertFalse('admin: tidak bisa menangguhkan diri sendiri', (bool) $selfSuspend['ok']);
    $selfRevoke = AdminService::setUserAdmin($adminId, $adminId, false);
    $suite->assertFalse('admin: tidak bisa mencabut superadmin sendiri', (bool) $selfRevoke['ok']);
    $suite->assertSame('admin: superadmin terakhir tetap aktif', 1, AdminService::adminCount());

    // Aksi admin tercatat di audit log
    $auditLogs = AdminService::listAudit(['q' => 'admin.']);
    $loggedActions = array_column($auditLogs['rows'], 'action');
    foreach (['admin.user_status_changed', 'admin.user_plan_changed', 'admin.site_locked', 'admin.site_unlocked', 'admin.granted'] as $expectedAction) {
        $suite->assertTrue('admin: audit mencatat ' . $expectedAction, in_array($expectedAction, $loggedActions, true), $loggedActions);
    }
    $suite->assertSame('admin: audit log menyertakan email aktor', true, in_array('admin.fixture@example.test', array_column($auditLogs['rows'], 'user_email'), true));

    // Daftar pembayaran
    Database::execute(
        'INSERT INTO payment_logs (user_id, amount, plan_code, payment_method, reference_id, status, notes, verified_at, created_at)
         VALUES (?, 100000, \'premium\', \'qris_manual\', \'ADMIN-TEST-001\', \'paid\', \'uji admin\', ?, ?)',
        [$tenantId, Database::utcNowMinusDays(1), Database::utcNowMinusDays(1)]
    );
    $payments = AdminService::listPayments([]);
    $suite->assertTrue('admin: daftar pembayaran memuat transaksi', $payments['total'] >= 1, $payments['total']);
    $suite->assertTrue('admin: ringkasan pembayaran menghitung total lunas', (int) $payments['summary']['paid_total'] >= 100000, $payments['summary']);
    $paidOnly = AdminService::listPayments(['status' => 'paid']);
    $suite->assertTrue('admin: filter status pembayaran konsisten', array_reduce(
        $paidOnly['rows'],
        static fn(bool $carry, array $row): bool => $carry && $row['status'] === 'paid',
        true
    ));
}

// ---------------------------------------------------------------------------
// 10b. Paket internal superadmin: tanpa tagihan bulanan, tanpa batas resource
// ---------------------------------------------------------------------------
if ($shouldRun('unlimited') || $shouldRun('admin')) {
    $suite->startGroup('unlimited');

    $staffReg = AuthService::register('Staff Unlimited', 'staff.unlimited@example.test', 'SecretFrom2026!', 'free');
    $staffId = (int) ($staffReg['user_id'] ?? 0);
    $suite->assertSame('unlimited: promote fixture ke superadmin', ['ok' => true], AdminService::setUserAdmin($staffId, $staffId, true));

    $staffPlan = SubscriptionService::planForUserId($staffId);
    $suite->assertSame('unlimited: superadmin memakai paket unlimited', 'unlimited', (string) $staffPlan['code']);
    $suite->assertTrue('unlimited: paket ditandai unlimited', SubscriptionService::isUnlimitedPlan($staffPlan));
    $suite->assertSame('unlimited: tagihan bulanan nol', 0, (int) $staffPlan['price_idr']);
    $suite->assertTrue('unlimited: batas domain jauh di atas Premium', (int) $staffPlan['max_domains'] > (int) Config::plan('premium')['max_domains'], $staffPlan['max_domains']);
    $suite->assertTrue('unlimited: kuota pageview jauh di atas Premium', (int) $staffPlan['monthly_pageviews'] > (int) Config::plan('premium')['monthly_pageviews'], $staffPlan['monthly_pageviews']);
    $suite->assertTrue('unlimited: retensi data lebih panjang dari Premium', (int) $staffPlan['retention_days'] > (int) Config::plan('premium')['retention_days'], $staffPlan['retention_days']);

    $staffBilling = SubscriptionService::ensureUserBilling($staffId);
    $suite->assertSame('unlimited: paket efektif di billing adalah unlimited', 'unlimited', (string) $staffBilling['plan']['code']);
    $suite->assertSame('unlimited: langganan tidak pernah berstatus trial/expired', 'active', (string) $staffBilling['subscription']['status']);
    $suite->assertSame('unlimited: nominal langganan Rp 0', 0, (int) $staffBilling['subscription']['amount_idr']);
    $suite->assertSame('unlimited: kuota usage memakai paket unlimited', (int) $staffPlan['monthly_pageviews'], (int) $staffBilling['usage']['quota_limit']);

    $publicPlans = SubscriptionService::publicPlans();
    $suite->assertSame('unlimited: paket publik tetap tiga', 3, count($publicPlans));
    $suite->assertFalse('unlimited: paket internal tidak dijual di halaman billing', array_key_exists('unlimited', $publicPlans), array_keys($publicPlans));

    // Batas domain: tenant Free mentok di 1, superadmin tidak dibatasi.
    SiteService::createSite($staffId, ['domain' => 'staff-satu.example.test'], $staffId);
    SiteService::createSite($staffId, ['domain' => 'staff-dua.example.test'], $staffId);
    SiteService::createSite($staffId, ['domain' => 'staff-tiga.example.test'], $staffId);
    $suite->assertSame(
        'unlimited: superadmin bisa melewati batas domain paket tersimpan',
        3,
        (int) Database::fetchValue('SELECT COUNT(*) FROM sites WHERE user_id = ? AND is_locked = 0', [$staffId])
    );

    // Kuota: usage sengaja melewati batas untuk memastikan tidak ada grace/pause.
    Database::execute(
        'UPDATE usage_monthly SET pageviews_count = quota_limit + 5000, status = \'ok\', grace_started_at = NULL, grace_ends_at = NULL WHERE user_id = ?',
        [$staffId]
    );
    $staffQuota = SubscriptionService::checkCollectorQuota($staffId);
    $suite->assertTrue('unlimited: ingestion tetap diterima meski usage melewati kuota', $staffQuota['allowed']);
    $suite->assertSame('unlimited: status kuota tetap ok (tanpa grace/paused)', 'ok', (string) $staffQuota['status']);
    $suite->assertFalse('unlimited: tidak masuk grace period', $staffQuota['in_grace']);
    $notifBefore = (int) Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$staffId]);
    SubscriptionService::recordUsage($staffId, (int) Database::fetchValue('SELECT id FROM sites WHERE user_id = ? ORDER BY id LIMIT 1', [$staffId]), true);
    $suite->assertSame(
        'unlimited: pemakaian tinggi tidak memunculkan notifikasi kuota',
        $notifBefore,
        (int) Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$staffId])
    );
    $suite->assertSame('unlimited: usage tidak pernah dipause', 'ok', (string) Database::fetchValue('SELECT status FROM usage_monthly WHERE user_id = ?', [$staffId]));

    // Tidak ada tagihan/invoice untuk superadmin.
    $suite->assertThrows(
        'unlimited: changePlan menolak akun superadmin',
        \DomainException::class,
        static fn() => SubscriptionService::changePlan($staffId, 'premium', 'active')
    );
    $suite->assertThrows(
        'unlimited: requestPlanChange (self-service) menolak superadmin',
        \DomainException::class,
        static fn() => SubscriptionService::requestPlanChange($staffId, 'premium')
    );
    $suite->assertSame(
        'unlimited: konsol admin tidak bisa mengubah paket superadmin',
        false,
        (bool) (AdminService::setUserPlan($staffId, $staffId, 'premium')['ok'] ?? true)
    );
    $suite->assertSame(
        'unlimited: tidak ada baris pembayaran untuk superadmin',
        0,
        (int) Database::fetchValue('SELECT COUNT(*) FROM payment_logs WHERE user_id = ?', [$staffId])
    );
    $suite->assertThrows(
        'unlimited: paket internal tidak bisa dipilih tenant',
        \InvalidArgumentException::class,
        static fn() => SubscriptionService::requestPlanChange((int) Database::fetchValue("SELECT id FROM users WHERE email = 'tenant.biasa@example.test'"), 'unlimited')
    );
    $suite->assertSame('unlimited: planRank menempatkan unlimited di atas Premium', 4, SubscriptionService::planRank('unlimited'));

    // Billing view: superadmin tidak melihat matriks paket / form pembayaran.
    $billingViewSource = (string) file_get_contents($rootDir . '/src/Views/dashboard/billing.php');
    $suite->assertContains('unlimited: halaman billing punya panel khusus superadmin', '$isUnlimitedPlan', $billingViewSource);
    $suite->assertContains('unlimited: panel superadmin menyatakan tanpa tagihan', 'never billed', $billingViewSource);
    $suite->assertContains('unlimited: matriks paket memakai daftar publik', 'SubscriptionService::publicPlans()', $billingViewSource);
    $billingApiSource = (string) file_get_contents($rootDir . '/public/api/billing.php');
    $suite->assertContains('unlimited: API billing menyembunyikan paket internal', 'SubscriptionService::publicPlans()', $billingApiSource);
    $suite->assertContains('unlimited: API billing memblokir superadmin', 'isAdminUser($ownerId)', $billingApiSource);

    // Laporan domain milik superadmin memakai gate paket unlimited.
    $staffSiteId = (int) Database::fetchValue('SELECT id FROM sites WHERE user_id = ? ORDER BY id LIMIT 1', [$staffId]);
    $staffReport = ReportService::build($staffSiteId, (int) gmdate('Y'), (int) gmdate('n'), 'unlimited');
    $suite->assertTrue('unlimited: laporan superadmin membuka semua dimensi', $staffReport['plan_gates']['hosts'] && $staffReport['plan_gates']['search']);

    // Toolbar laporan: select tahun tidak boleh melebar 100% (menabrak tombol JPG).
    $reportsViewSource = (string) file_get_contents($rootDir . '/src/Views/dashboard/reports.php');
    $suite->assertSame(
        'unlimited: kedua select bulan/tahun laporan memakai lebar intrinsik (tidak 100%)',
        2,
        substr_count($reportsViewSource, 'sm:w-auto sm:flex-none" aria-label=')
    );
    $suite->assertContains('unlimited: tombol JPG laporan memakai tinggi seragam', 'id="exportJpgBtn" class="from-btn-primary h-9', $reportsViewSource);
}

// ---------------------------------------------------------------------------
// 11. Konfigurasi aplikasi (SettingsService, rahasia terenkripsi, allowlist IP)
// ---------------------------------------------------------------------------
if ($shouldRun('config')) {
    $suite->startGroup('config');

    $ownerReg = AuthService::register('Config Owner', 'config.owner@example.test', 'SecretFrom2026!', 'premium');
    $ownerId = (int) ($ownerReg['user_id'] ?? 0);

    $defaults = SettingsService::defaults();
    $suite->assertTrue('config: default memuat branding & payment', isset($defaults['branding.app_name'], $defaults['payment.provider']), array_keys($defaults));
    $suite->assertSame('config: payment aktif secara default', true, SettingsService::paymentEnabled());
    $suite->assertSame('config: bot dicatat secara default', true, SettingsService::recordBots());

    $result = SettingsService::save(['s' => [
        'branding.app_name' => 'From Test',
        'branding.app_url' => 'https://analytics.example.test',
        'branding.support_email' => 'dukungan@example.test',
        'payment.bank_name' => 'BCA',
        'payment.bank_account_number' => '1234567890',
        'payment.instructions' => 'Transfer lalu kirim bukti.',
        'payment.api_key' => 'super-secret-api-key',
        'payment.webhook_secret' => 'whsec-test-1234',
        'payment.auto_activate_on_paid' => '1',
        'analytics.record_bots' => '0',
    ]], $ownerId);
    $suite->assertTrue('config: simpan pengaturan berhasil', $result['ok'], $result['errors']);
    $suite->assertContains('config: perubahan tercatat', 'branding.app_name', implode(',', $result['changed']));
    $suite->assertSame('config: nama aplikasi tersimpan', 'From Test', SettingsService::appName());
    $suite->assertSame('config: URL aplikasi tersimpan tanpa trailing slash', 'https://analytics.example.test', SettingsService::appUrl());
    $suite->assertSame('config: record_bots mengikuti setting', false, SettingsService::recordBots());

    $rawApiKey = (string) Database::fetchValue('SELECT setting_value FROM app_settings WHERE setting_key = ?', ['payment.api_key']);
    $suite->assertTrue('config: API key tidak tersimpan plaintext', $rawApiKey !== 'super-secret-api-key' && $rawApiKey !== '', strlen($rawApiKey));
    $suite->assertSame('config: API key bisa didekripsi internal', 'super-secret-api-key', SettingsService::payment()['payment.api_key']);
    $suite->assertSame('config: nilai rahasia tidak dikirim ke view', '', SettingsService::all(false)['payment.api_key']);
    $suite->assertTrue('config: rahasia terdaftar tersimpan', in_array('payment.api_key', SettingsService::savedSecrets(), true));
    $suite->assertSame('config: webhook secret terdekripsi', 'whsec-test-1234', SettingsService::payment()['payment.webhook_secret']);

    $badEmail = SettingsService::save(['s' => ['branding.support_email' => 'bukan-email']], $ownerId);
    $suite->assertFalse('config: email tidak valid ditolak', $badEmail['ok']);
    $badUrl = SettingsService::save(['s' => ['branding.app_url' => 'ftp://salah']], $ownerId);
    $suite->assertFalse('config: URL non-http ditolak', $badUrl['ok']);
    $badSelect = SettingsService::save(['s' => ['payment.provider' => 'paypal']], $ownerId);
    $suite->assertFalse('config: pilihan select tak dikenal ditolak', $badSelect['ok']);
    $badIps = SettingsService::save(['s' => ['security.admin_ip_allowlist' => '999.1.1.1, 10.0.0.0/33']], $ownerId);
    $suite->assertFalse('config: allowlist IP tidak valid ditolak', $badIps['ok']);

    $suite->assertTrue('config: allowlist kosong mengizinkan semua IP', SettingsService::adminIpAllowed('203.0.113.9'));
    SettingsService::save(['s' => ['security.admin_ip_allowlist' => '10.0.0.0/8, 203.0.113.7']], $ownerId);
    $suite->assertTrue('config: CIDR cocok', SettingsService::adminIpAllowed('10.4.5.6'));
    $suite->assertTrue('config: IP tunggal cocok', SettingsService::adminIpAllowed('203.0.113.7'));
    $suite->assertFalse('config: IP di luar allowlist ditolak', SettingsService::adminIpAllowed('198.51.100.20'));
    SettingsService::save(['s' => ['security.admin_ip_allowlist' => '']], $ownerId);

    SettingsService::save(['s' => ['payment.enabled' => '0']], $ownerId);
    $suite->assertSame('config: pembayaran bisa dinonaktifkan', false, SettingsService::paymentEnabled());
    SettingsService::save(['s' => ['payment.enabled' => '1']], $ownerId);
    $suite->assertSame('config: pembayaran bisa diaktifkan kembali', true, SettingsService::paymentEnabled());

    $clear = SettingsService::save(['s' => ['payment.api_key' => '', 'payment.api_key__clear' => '1']], $ownerId);
    $suite->assertTrue('config: rahasia bisa dihapus', $clear['ok']);
    $suite->assertSame('config: rahasia terhapus dari daftar tersimpan', false, in_array('payment.api_key', SettingsService::savedSecrets(), true));

    $actions = array_column(AdminService::listAudit(['q' => 'admin.settings'])['rows'], 'action');
    $suite->assertTrue('config: perubahan pengaturan masuk audit log', in_array('admin.settings_updated', $actions, true), $actions);
}

// ---------------------------------------------------------------------------
// 12. Laporan bulanan bergaya AWStats (ReportService)
// ---------------------------------------------------------------------------
if ($shouldRun('reports')) {
    $suite->startGroup('reports');

    $reg = AuthService::register('Report Owner', 'report.owner@example.test', 'SecretFrom2026!', 'premium');
    $userId = (int) ($reg['user_id'] ?? 0);
    $site = SiteService::createSite($userId, ['name' => 'Report Site', 'domain' => 'report.example.test'], $userId);
    $siteId = (int) ($site['id'] ?? $site['site']['id'] ?? 0);

    // Data uji: distribusi lintas hari, jam, file download, 404, dan satu baris bot.
    $day1 = '2026-03-04 09:15:00';
    $day2 = '2026-03-05 21:40:00';
    $rows = [
        ['pageview', '/', 'google.com', 'ID', 'Jakarta', 'desktop', 'Chrome', 'Windows', 'google', 'analytics tanpa cookie', 0, $day1, 'visitorA'],
        ['pageview', '/harga', 'Direct', 'ID', 'Bandung', 'mobile', 'Safari', 'iOS', null, null, 0, $day1, 'visitorA'],
        ['pageview', '/panduan.pdf', 'bing.com', 'SG', 'Singapore', 'desktop', 'Firefox', 'Linux', 'bing', 'tracking tanpa gdpr', 0, $day2, 'visitorB'],
        ['pageview', '/', 'google.com', 'US', 'New York', 'desktop', 'Chrome', 'macOS', 'google', 'privacy analytics', 0, $day2, 'visitorC'],
        ['heartbeat', '/', 'Direct', 'ID', 'Jakarta', 'desktop', 'Chrome', 'Windows', null, null, 120, $day1, 'visitorA'],
        ['404', '/hilang', 'Direct', 'ID', 'Jakarta', 'desktop', 'Chrome', 'Windows', null, null, 0, $day2, 'visitorB'],
    ];
    foreach ($rows as [$type, $path, $ref, $country, $city, $device, $browser, $os, $engine, $query, $duration, $createdAt, $visitor]) {
        Database::execute(
            'INSERT INTO raw_events (site_id, visitor_hash, session_id, event_type, event_name, path, referrer_domain, country_code, city,
                device_type, browser, os, search_engine, search_query, utm_source, utm_medium, utm_campaign, duration_sec, created_at)
             VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?, ?)',
            [$siteId, $visitor . '-hash', 'sess_' . $visitor . '_' . substr($createdAt, 8, 2), $type, $path, $ref, $country, $city,
                $device, $browser, $os, $engine, $query, $duration, $createdAt]
        );
    }
    Database::execute(
        'INSERT INTO bot_hits (site_id, bot_name, path, country_code, user_agent_family, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$siteId, 'Googlebot', '/', 'US', 'Bot', $day1]
    );
    Database::execute(
        'INSERT INTO bot_hits (site_id, bot_name, path, country_code, user_agent_family, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$siteId, 'AhrefsBot', '/panduan.pdf', 'SG', 'Bot', $day2]
    );

    $report = ReportService::build($siteId, 2026, 3, 'premium');
    $suite->assertSame('reports: label periode (English default)', 'March 2026', $report['period']['label']);
    $suite->assertSame('reports: pageview bulan terpilih', 4, (int) $report['summary']['pageviews']);
    $suite->assertSame('reports: visitor unik', 3, (int) $report['summary']['unique_visitors']);
    $suite->assertSame('reports: 404 terhitung', 1, (int) $report['summary']['not_found']);
    $suite->assertSame('reports: hit bot terhitung terpisah', 2, (int) $report['summary']['bots']);
    $suite->assertSame('reports: monthly history 12 bulan', 12, count($report['monthly_history']));
    $suite->assertSame('reports: days of month = 31 (March)', 31, count($report['days_of_month']));
    $suite->assertSame('reports: days of week 7 baris', 7, count($report['days_of_week']));
    $suite->assertSame('reports: hours 24 baris', 24, count($report['hours']));
    $suite->assertSame('reports: distribusi jam pukul 09', 2, (int) $report['hours'][9]['pageviews']);
    $suite->assertSame('reports: distribusi jam pukul 21', 2, (int) $report['hours'][21]['pageviews']);

    $localeCodes = array_column($report['locales'], 'code');
    $suite->assertTrue('reports: locales memuat ID & SG', in_array('ID', $localeCodes, true) && in_array('SG', $localeCodes, true), $localeCodes);
    $suite->assertTrue('reports: hosts anonim tersedia', count($report['hosts']) === 3 && strlen((string) $report['hosts'][0]['visitor_hash']) > 5, count($report['hosts']));
    $suite->assertSame('reports: authenticated users kosong by design', [], $report['authenticated_users']);

    $botNames = array_column($report['robots'], 'bot_name');
    $suite->assertTrue('reports: robots memuat Googlebot & AhrefsBot', in_array('Googlebot', $botNames, true) && in_array('AhrefsBot', $botNames, true), $botNames);
    $suite->assertSame('reports: durasi 6 bucket', 6, count($report['durations']));
    $suite->assertSame('reports: bucket 1-3 menit berisi 1 sesi', 1, (int) $report['durations'][3]['sessions']);
    $suite->assertContains('reports: file type pdf terdeteksi', 'pdf', implode(',', array_column($report['file_types'], 'type')));
    $suite->assertContains('reports: downloads memuat pdf', '/panduan.pdf', implode(',', array_column($report['downloads'], 'path')));
    $suite->assertContains('reports: pages-url memuat /harga', '/harga', implode(',', array_column($report['pages_url'], 'path')));

    $osLabels = array_column($report['os'], 'label');
    $suite->assertTrue('reports: OS terkelompok', in_array('Windows', $osLabels, true) && in_array('iOS', $osLabels, true), $osLabels);
    $browserLabels = array_column($report['browsers'], 'label');
    $suite->assertTrue('reports: browser terkelompok', in_array('Chrome', $browserLabels, true), $browserLabels);
    $referrers = array_column($report['connect_from'], 'label');
    $suite->assertTrue('reports: sumber kunjungan terkelompok', in_array('google.com', $referrers, true) && in_array('Direct', $referrers, true), $referrers);

    $suite->assertSame('reports: search engine terdeteksi (3 pageview)', 3, (int) (array_sum(array_column($report['search_engines'], 'hits'))));
    $phrases = array_column($report['search_keyphrases'], 'phrase');
    $suite->assertTrue('reports: keyphrase tersimpan', in_array('analytics tanpa cookie', $phrases, true), $phrases);
    $keywords = array_column($report['search_keywords'], 'keyword');
    $suite->assertTrue('reports: kata kunci dipecah dari keyphrase', in_array('analytics', $keywords, true) && in_array('privacy', $keywords, true), $keywords);

    $statusLabels = implode('|', array_column($report['http_status'], 'label'));
    $suite->assertContains('reports: status 200 tercatat', '200 OK', $statusLabels);
    $suite->assertContains('reports: status 404 tercatat', '404 Not Found', $statusLabels);

    $suite->assertTrue('reports: tahun tersedia memuat 2026', in_array(2026, ReportService::availableYears($siteId), true), ReportService::availableYears($siteId));

    $freeReport = ReportService::build($siteId, 2026, 3, 'free');
    $suite->assertSame('reports: free plan menyembunyikan hosts', [], $freeReport['hosts']);
    $suite->assertSame('reports: free plan menyembunyikan pencarian', [], $freeReport['search_keyphrases']);
    $suite->assertSame('reports: free plan tetap menampilkan summary', 4, (int) $freeReport['summary']['pageviews']);

    // Parser referrer mesin pencari
    $search = Security::parseSearchReferrer('https://www.google.com/search?q=analytics+privasi&hl=id');
    $suite->assertSame('reports: parser google -> engine', 'google', $search['engine']);
    $suite->assertSame('reports: parser google -> query', 'analytics privasi', $search['query']);
    $suite->assertSame('reports: referrer non-search diabaikan', ['engine' => null, 'query' => null], Security::parseSearchReferrer('https://github.com/pikselan/from'));

    // Nama bot dari user-agent
    $suite->assertSame('reports: Googlebot dikenali', 'Googlebot', \From\Services\GeoService::botName('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'));
    $suite->assertSame('reports: curl dikenali', 'curl', \From\Services\GeoService::botName('curl/8.4.0'));

    // -----------------------------------------------------------------------
    // Grafik SVG & lembar ekspor (Chart + ReportExportService)
    // -----------------------------------------------------------------------
    $bars = Chart::bars([
        ['label' => 'Jan 26', 'value' => 10],
        ['label' => 'Feb 26', 'value' => 30],
    ], 80);
    $suite->assertContains('chart: bars menghasilkan svg', '<svg viewBox="0 0 320 80"', $bars);
    $suite->assertSame('chart: bars satu rect per baris', 2, substr_count($bars, '<rect'));
    $suite->assertContains('chart: bars menyertakan label terakhir', 'Feb 26', $bars);
    $suite->assertContains('chart: bars kosong -> empty state', 'No data yet.', Chart::bars([], 60));

    $hbars = Chart::hbars([['label' => 'windows', 'hits' => 122], ['label' => 'macOS', 'hits' => 109]], 'label', 'hits', 5);
    $suite->assertContains('chart: hbars memuat label', 'windows', $hbars);
    $suite->assertContains('chart: hbars memformat nilai ribuan', '1.234', Chart::hbars([['label' => 'x', 'hits' => 1234]], 'label', 'hits', 3));
    $suite->assertContains('chart: donut menampilkan total', '>1.2k<', Chart::donut([['label' => 'a', 'hits' => 900], ['label' => 'b', 'hits' => 300]], 'label', 'hits', 90, 3));
    $suite->assertContains('chart: legend memuat persen', '75%', Chart::legend([['label' => 'a', 'hits' => 3], ['label' => 'b', 'hits' => 1]], 'label', 'hits', 3));

    // ------------------------------------------------------------ i18n (EN default, ID opsional)
    $suite->assertSame('i18n: default locale English', 'en', I18n::locale());
    $suite->assertSame('i18n: fallback ke teks Inggris', 'Never translated string', I18n::t('Never translated string'));
    $suite->assertSame('i18n: placeholder diganti', 'Halo Raka', I18n::t('Halo :name', ['name' => 'Raka']));
    I18n::setLocale('id');
    $suite->assertSame('i18n: locale id aktif', 'id', I18n::locale());
    $suite->assertSame('i18n: html lang id', 'id', I18n::htmlLang());
    $suite->assertSame('i18n: katalog id dipakai', 'Keluar', I18n::t('Sign out'));
    $suite->assertSame('i18n: label bulan id', 'Maret 2026', ReportService::build($siteId, 2026, 3, 'premium')['period']['label']);
    $suite->assertSame('i18n: label hari id', 'Senin', I18n::t('Monday'));
    $_SERVER['REQUEST_URI'] = '/app/reports?range=30d';
    $suite->assertSame('i18n: switchUrl mempertahankan path', '/app/reports?lang=id', I18n::switchUrl('id'));
    unset($_SERVER['REQUEST_URI']);
    I18n::setLocale('en');
    $suite->assertSame('i18n: kembali ke English', 'Sign out', I18n::t('Sign out'));

    $suite->assertContains('chart: area butuh >= 2 titik', 'No data yet.', Chart::area([['label' => '1', 'value' => 1]], 60));

    $embedded = Chart::embed($bars, 10, 20, 300, 90);
    $suite->assertContains('chart: embed menambahkan posisi', '<svg x="10" y="20" width="300" height="90"', $embedded);
    $suite->assertFalse('chart: embed membuang atribut class', str_contains($embedded, 'class="w-full"'), $embedded);
    $suite->assertContains('chart: embed fallback teks', 'No data yet.', Chart::embed(Chart::emptyState(40), 0, 0, 100, 40));

    $sheet = ReportExportService::visual($report, ['domain' => 'contoh.test']);
    $suite->assertContains('export: kanvas A4 portrait', 'width="1240" height="1754"', $sheet);
    $suite->assertContains('export: memuat domain aktif', 'contoh.test', $sheet);
    $suite->assertContains('export: memuat label periode', 'March 2026', $sheet);
    $suite->assertContains('export: memuat panel locales', 'LOCALES (TOP 25)', $sheet);
    $suite->assertContains('export: memuat catatan privasi', 'visitor IPs are never stored', $sheet);
    $suite->assertSame('export: semua svg tertutup', substr_count($sheet, '<svg'), substr_count($sheet, '</svg>'));
    $suite->assertSame('export: tiga belas svg (lembar + 12 panel)', 13, substr_count($sheet, '<svg'));
}


// ---------------------------------------------------------------------------
// Ops, keamanan akun & growth (Fase 9)
// ---------------------------------------------------------------------------
$suite->startGroup('ui');

// Tracker t.js: pernah rusak karena blok RUM ditempel tanpa pemisah sehingga
// (a) Web Vitals tidak pernah dikirim, (b) popstate melempar TypeError, dan
// (c) normalisasi path memotong karakter terakhir setiap URL.
$trackerJs = (string) file_get_contents($rootDir . '/public/t.js');
$suite->assertTrue('ui: tracker size stays under the documented 3 KB', strlen($trackerJs) < 3072, strlen($trackerJs));
$suite->assertContains('ui: tracker ships Core Web Vitals (PerformanceObserver)', 'PerformanceObserver', $trackerJs);
$suite->assertContains('ui: tracker posts vitals events', "t:'vitals'", $trackerJs);
$suite->assertFalse('ui: tracker no longer nests the vitals block inside a pageview call', str_contains($trackerJs, 'V()(()=>'), 'regresi blok RUM');
$suite->assertContains('ui: tracker strips trailing slashes only', "charAt(a.length-1)=='/'", $trackerJs);
$suite->assertContains('ui: tracker keeps the utm parser', 'utm_', $trackerJs);
$suite->assertContains('ui: tracker exposes window.from.track', 'window.from={track', $trackerJs);

// Collector: setiap jalur galat wajib memakai Security yang di-import,
// kalau tidak PHP fatal "Class Security not found" (HTTP 500 + bocor path).
$collectorSource = (string) file_get_contents($rootDir . '/public/api/collect.php');
$suite->assertContains('ui: collector imports the Security helper it calls', 'use From\\Core\\Security;', $collectorSource);
$suite->assertContains('ui: collector rejects oversized payloads with 413', "'PAYLOAD_TOO_LARGE'", $collectorSource);
$suite->assertContains('ui: collector rejects non-POST with 405', "'METHOD_NOT_ALLOWED'", $collectorSource);
$sitesApiSource = (string) file_get_contents($rootDir . '/public/api/sites.php');
$suite->assertContains('ui: sites api builds snippets from the configured app URL', 'SettingsService::appUrl()', $sitesApiSource);
$sitesViewSource = (string) file_get_contents($rootDir . '/src/Views/dashboard/sites.php');
$suite->assertContains('ui: snippet size label is measured, not hardcoded', "t('Snippet in <head> (:size)'", $sitesViewSource);

// ---------------------------------------------------------------- UI & keamanan rute
$view = static fn(string $rel): string => (string) file_get_contents($rootDir . '/src/Views/' . $rel);

$suite->assertSame('ui: tombol Cetak hanya memicu satu dialog', 1, substr_count($view('dashboard/reports.php'), 'frame.contentWindow.print()'));
$suite->assertTrue('ui: lembar cetak menunggu gambar selesai dimuat', str_contains($view('dashboard/reports.php'), "image.addEventListener('load'"));
$suite->assertTrue('ui: kartu laporan bisa menyusut di ponsel', str_contains($view('dashboard/reports.php'), 'report-card from-card min-w-0'));
$suite->assertSame('ui: semua kanvas laporan dibatasi lebar induk', substr_count($view('dashboard/reports.php'), '<canvas'), substr_count($view('dashboard/reports.php'), 'class="max-w-full"'));
$suite->assertTrue('ui: sidebar dashboard tanpa pemilih bahasa', !str_contains($view('layout.php'), '<span class="text-slate-500 dark:text-slate-400"><?= t(\'Language\') ?></span>'));
$suite->assertTrue('ui: topbar dashboard punya pemilih bahasa', str_contains($view('layout.php'), 'I18n::switchUrl($locale)'));

$dashboardViews = glob($rootDir . '/src/Views/dashboard/*.php') ?: [];
$adminRefs = array_values(array_filter($dashboardViews, static fn(string $f): bool => str_contains((string) file_get_contents($f), '/admin')));
$suite->assertSame('ui: view tenant tidak menautkan rute /admin', [], $adminRefs);
$suite->assertTrue('ui: halaman pengaturan tanpa blok "Admin notes"', !str_contains($view('dashboard/settings.php'), "t('Admin notes')"));

$suite->assertTrue('ui: homepage punya drawer navigasi mobile', str_contains($view('landing.php'), 'id="landingMenu"') && str_contains($view('landing.php'), 'id="landingMenuBtn"'));
$suite->assertTrue('ui: badge Privacy-First disembunyikan di ponsel', str_contains($view('landing.php'), 'from-badge hidden shrink-0'));

$suite->assertTrue('ui: snippet domain membungkus baris', str_contains($view('dashboard/sites.php'), 'whitespace-pre-wrap break-all'));
$suite->assertTrue('ui: pemicu chat/latency punya pesan kosong terlokalisasi', str_contains((string) file_get_contents($rootDir . '/public/assets/js/charts.js'), 'data-empty'));
$suite->assertTrue('security: panel admin mengirim noindex + no-store', str_contains((string) file_get_contents($rootDir . '/src/Http/AdminRouter.php'), "X-Robots-Tag: noindex, nofollow") && str_contains((string) file_get_contents($rootDir . '/src/Http/AdminRouter.php'), "Cache-Control: no-store"));
$suite->assertTrue('security: /robots.txt melarang area privat', str_contains((string) file_get_contents($rootDir . '/public/index.php'), "Disallow: /admin"));
$suite->assertTrue('ui: dashboard mengirim noindex', str_contains($view('layout.php'), "header('X-Robots-Tag: noindex, nofollow')"));

$suite->startGroup('ops');

// TOTP (RFC 6238) — veem kode konsisten & verifikasi jendela waktu
$secret = TotpService::generateSecret();
$suite->assertTrue('ops: secret base32 valid', preg_match('/^[A-Z2-7]{16,}$/', $secret) === 1, $secret);
$suite->assertSame('ops: base32 roundtrip utuh', $secret, TotpService::base32Encode(TotpService::base32Decode($secret)));
$fixedTs = 1770000000;
$suite->assertSame('ops: TOTP 6 digit deterministik', TotpService::code($secret, $fixedTs), TotpService::code($secret, $fixedTs));
$suite->assertTrue('ops: TOTP verifikasi kode saat ini', TotpService::verify($secret, TotpService::code($secret)));
$suite->assertFalse('ops: TOTP menolak kode salah', TotpService::verify($secret, '000000'));
$suite->assertContains('ops: otpauth URI berisi secret', 'secret=' . $secret, TotpService::otpauthUri($secret, 'demo@from.app', 'From'));

// Email outbox (transport log)
$queued = MailService::queue('tester@from.app', 'Uji antrean email', 'Isi email uji');
$suite->assertTrue('ops: email masuk antrean', $queued > 0, $queued);
$flush = MailService::flush(5);
$suite->assertTrue('ops: antrean email diproses', $flush['sent'] >= 1, $flush);
$suite->assertSame('ops: transport email default log', 'log', MailService::transport());

// Health & retensi
$health = OpsService::health();
$suite->assertTrue('ops: health memuat 7 pemeriksaan', count($health['checks']) === 7, count($health['checks']));
$suite->assertTrue('ops: health database ok', (bool) ($health['checks'][0]['ok'] ?? false));
$purge = OpsService::purgeOldData(1);
$suite->assertTrue('ops: purge retensi mengembalikan cutoff', isset($purge['cutoff']) && $purge['cutoff'] !== '');
$suite->assertContains('ops: format ukuran manusiawi', 'KB', OpsService::humanSize(2048));

// Growth: anotasi, goal & funnel
$growthSite = Database::fetchOne('SELECT id, user_id FROM sites ORDER BY id ASC LIMIT 1');
if ($growthSite === null) {
    // Grup ini bisa dijalankan mandiri (--group=ops): buat fixture minimal.
    $fixtureEmail = 'ops-fixture-' . getmypid() . '@from.app';
    AuthService::register('Ops Fixture', $fixtureEmail, 'OpsFixture2026!');
    $fixtureUser = Database::fetchOne('SELECT id FROM users WHERE email = ?', [$fixtureEmail]);
    $growthUserId = (int) ($fixtureUser['id'] ?? 0);
    Database::execute(
        'INSERT INTO sites (user_id, name, site_key, domain, timezone, is_active, is_locked, created_at, updated_at) VALUES (?, ?, ?, ?, \'UTC\', 1, 0, ?, ?)',
        [$growthUserId, 'Ops Fixture', substr(hash('sha1', $fixtureEmail), 0, 16), 'ops-fixture.example.test', Database::nowUtc(), Database::nowUtc()]
    );
    $growthSiteId = (int) Database::fetchValue('SELECT MAX(id) FROM sites WHERE user_id = ?', [$growthUserId]);
} else {
    $growthUserId = (int) $growthSite['user_id'];
    $growthSiteId = (int) $growthSite['id'];
}
$annotation = GrowthService::addAnnotation($growthSiteId, $growthUserId, 'Deploy uji', 'deploy', gmdate('Y-m-d'));
$suite->assertTrue('ops: anotasi tersimpan', !empty($annotation['ok']), $annotation);
$suite->assertTrue('ops: anotasi terbaca', count(GrowthService::annotations($growthSiteId)) >= 1);
$goal = GrowthService::addGoal($growthSiteId, $growthUserId, 'Halaman harga', 'path', 'harga');
$suite->assertTrue('ops: goal tersimpan', !empty($goal['ok']), $goal);
$funnel = GrowthService::funnel($growthSiteId, gmdate('Y-m-d H:i:s', time() - 86400), gmdate('Y-m-d H:i:s', time() + 86400));
$suite->assertTrue('ops: funnel menghitung goal', count($funnel['goals']) >= 1, $funnel['goals']);

// Alert rules
Database::execute('INSERT INTO raw_events (site_id, visitor_hash, session_id, event_type, path, created_at) VALUES (?, ?, \'sess-alert\', \'404\', \'/hilang-uji\', ?)', [$growthSiteId, 'alert-hash', Database::nowUtc()]);
$rule = AlertRuleService::create($growthUserId, $growthSiteId, 'not_found_spike', 1, 60, 'inapp');
$suite->assertTrue('ops: aturan alert dibuat', !empty($rule['ok']), $rule);
$evaluated = AlertRuleService::evaluate();
$suite->assertTrue('ops: cron alert mengevaluasi aturan', $evaluated['evaluated'] >= 1 && $evaluated['triggered'] >= 1, $evaluated);
$suite->assertTrue('ops: aturan alert terdaftar', count(AlertRuleService::listForOwner($growthUserId)) >= 1);

// Web vitals
$suite->assertSame('ops: rating CLS good', 'good', VitalsService::rating('cls', 0.05));
$suite->assertSame('ops: rating LCP poor', 'poor', VitalsService::rating('lcp', 5000));
$suite->assertTrue('ops: sampel vitals tersimpan', VitalsService::record($growthSiteId, 'lcp', 2100, '/', 'desktop'));
$vitals = VitalsService::summary($growthSiteId, 30);
$suite->assertTrue('ops: ringkasan vitals memuat LCP', ($vitals[0]['samples'] ?? 0) >= 1, $vitals[0]);

// Invoice PDF (header & trailer valid)
$paymentId = (int) Database::fetchValue('SELECT id FROM payment_logs ORDER BY id ASC LIMIT 1');
if ($paymentId > 0) {
    $paymentRow = Database::fetchOne('SELECT p.*, u.name AS customer_name, u.email AS customer_email FROM payment_logs p JOIN users u ON u.id = p.user_id WHERE p.id = ?', [$paymentId]);
    if ($paymentRow !== null) {
        $pdf = InvoiceService::render($paymentRow);
        $suite->assertTrue('ops: invoice PDF diawali %PDF', str_starts_with($pdf, '%PDF-1.4'));
        $suite->assertContains('ops: invoice PDF punya trailer', '%%EOF', $pdf);
        $suite->assertContains('ops: nomor invoice FROM-', 'FROM-', InvoiceService::number($paymentRow));
    }
}

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------
$suite->startGroup('summary');
$failures = $suite->failures();
$total = $suite->total();
$passed = $total - count($failures);

echo "\n" . str_repeat('-', 62) . "\n";
printf("From test suite: %d assertions, %d passed, %d failed\n", $total, $passed, count($failures));
if ($failures !== []) {
    echo "\nFailures:\n";
    foreach ($failures as $failure) {
        echo '  [' . $failure['group'] . '] ' . $failure['name'] . ($failure['detail'] !== '' ? ' :: ' . $failure['detail'] : '') . "\n";
    }
}
echo str_repeat('-', 62) . "\n";

Database::pdo()->exec('PRAGMA optimize');
@unlink($dbFile);
foreach (glob(dirname($dbFile) . '/testsuite-' . getmypid() . '.db*') ?: [] as $artifact) {
    @unlink($artifact);
}

if ($failures === []) {
    echo "RESULT: PASS\n";
    exit(0);
}

echo "RESULT: FAIL\n";
exit(1);
