<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Database;
use From\Core\I18n;
use From\Core\SsrfGuard;

/**
 * Security Header & TLS Hygiene Audit Service (Section 2C).
 * Enforces Hard Invariant #3 (SSRF guard on all probes) and computes A–F grade + actionable recommendations.
 */
final class SecurityAuditService
{
    /**
     * Perform full Security Header & TLS Hygiene audit for a site.
     *
     * @param array<string, mixed> $site
     * @return array<string, mixed>
     */
    public static function auditSite(array $site, bool $allowPrivateForTests = false): array
    {
        $siteId = (int) $site['id'];
        $ownerId = (int) $site['user_id'];
        $domain = (string) $site['domain'];

        // Determine target URL cleanly (if domain already includes port like 127.0.0.1:8080, use http for local test; production domains use https)
        $isLocalPort = str_contains($domain, ':');
        $httpsUrl = $isLocalPort ? 'http://' . $domain . '/' : 'https://' . $domain . '/';
        $httpUrl = 'http://' . $domain . '/';

        $resp = SsrfGuard::safeHttpFetch($httpsUrl, [
            'method' => 'GET',
            'timeout' => 10,
            'max_bytes' => 524288,
            'retries' => 1,
            'allow_private' => $allowPrivateForTests,
        ]);

        // Check HTTP -> HTTPS redirect (only for non-local domains)
        $httpsRedirect = false;
        if (!$isLocalPort) {
            $httpProbe = SsrfGuard::safeHttpFetch($httpUrl, [
                'method' => 'GET',
                'timeout' => 8,
                'max_bytes' => 65536,
                'max_redirects' => 0,
                'allow_private' => $allowPrivateForTests,
            ]);
            if (in_array($httpProbe['status_code'], [301, 302, 307, 308], true)) {
                $loc = strtolower((string) ($httpProbe['headers']['location'] ?? ''));
                if (str_starts_with($loc, 'https://')) {
                    $httpsRedirect = true;
                }
            } elseif ($httpProbe['redirect_chain'] !== [] && str_starts_with(strtolower($httpProbe['final_url']), 'https://')) {
                $httpsRedirect = true;
            }
        }

        // Inspect TLS certificate if HTTPS is used
        $tlsInfo = null;
        if (!$isLocalPort) {
            $tlsInfo = SsrfGuard::inspectTls($domain, 443, $allowPrivateForTests);
        }

        $errorMsg = $resp['error'];
        if (!empty($resp['ssrf_blocked'])
            || ($errorMsg !== null && str_contains(strtolower((string) $errorMsg), 'ssrf'))) {
            // Hard Invariant #3: explicitly reject blocked private/loopback/metadata targets!
            throw new \InvalidArgumentException('Audit ditolak oleh proteksi SSRF: ' . $errorMsg);
        }

        $eval = self::evaluateHeaders(
            $resp['headers'],
            $httpsRedirect,
            $tlsInfo,
            $isLocalPort
        );

        $now = Database::nowUtc();
        $sslExpiresAt = ($tlsInfo !== null && !empty($tlsInfo['ok'])) ? ($tlsInfo['expires_at'] ?? null) : null;

        Database::execute(
            'INSERT INTO security_audits (site_id, score, grade, https_redirect, ssl_expires_at, headers_json, recommendations_json, error_message, checked_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $siteId,
                $eval['score'],
                $eval['grade'],
                $httpsRedirect ? 1 : 0,
                $sslExpiresAt,
                json_encode($eval['headers_found'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($eval['recommendations'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $errorMsg !== null ? mb_substr($errorMsg, 0, 250) : null,
                $now,
            ]
        );

        // Trigger SSL expiry alert for Premium tenants if expiring within 14 days
        if ($tlsInfo !== null && !empty($tlsInfo['ok']) && isset($tlsInfo['days_remaining'])) {
            AlertService::notifySslExpiryIfNeeded($ownerId, $site, (int) $tlsInfo['days_remaining']);
        }

        return [
            'site_id' => $siteId,
            'target_url' => $httpsUrl,
            'status_code' => $resp['status_code'],
            'score' => $eval['score'],
            'grade' => $eval['grade'],
            'https_redirect' => $httpsRedirect,
            'ssl_expires_at' => $sslExpiresAt,
            'tls' => $tlsInfo,
            'headers_found' => $eval['headers_found'],
            'checks' => $eval['checks'],
            'recommendations' => $eval['recommendations'],
            'error' => $errorMsg,
            'checked_at' => $now,
        ];
    }

    /**
     * Pure deterministic header + TLS scoring engine (easy to test directly).
     *
     * @param array<string, string> $headers Lowercased response headers
     * @param ?array<string, mixed> $tlsInfo
     * @return array{
     *   score: int,
     *   grade: string,
     *   headers_found: array<string, string>,
     *   checks: list<array{header: string, present: bool, value: string, points: int, max_points: int}>,
     *   recommendations: list<array{header: string, severity: string, title: string, recommendation: string}>
     * }
     */
    public static function evaluateHeaders(array $headers, bool $httpsRedirect, ?array $tlsInfo, bool $isLocalDev = false): array
    {
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower(trim($k))] = trim($v);
        }

        $rules = [
            'strict-transport-security' => [
                'label' => 'Strict-Transport-Security (HSTS)',
                'points' => 20,
                'severity' => 'high',
                'title' => I18n::t('Enable the HSTS header'),
                'rec' => I18n::t('Add the Strict-Transport-Security: max-age=31536000; includeSubDomains; preload header.'),
            ],
            'content-security-policy' => [
                'label' => 'Content-Security-Policy (CSP)',
                'points' => 25,
                'severity' => 'high',
                'title' => I18n::t('Apply a Content-Security-Policy (CSP)'),
                'rec' => I18n::t('Add a Content-Security-Policy header to restrict script/iframe sources and prevent XSS.'),
            ],
            'x-frame-options' => [
                'label' => 'X-Frame-Options',
                'points' => 15,
                'severity' => 'medium',
                'title' => I18n::t('Prevent clickjacking with X-Frame-Options'),
                'rec' => I18n::t('Set the X-Frame-Options: SAMEORIGIN or DENY header.'),
            ],
            'x-content-type-options' => [
                'label' => 'X-Content-Type-Options',
                'points' => 15,
                'severity' => 'medium',
                'title' => I18n::t('Prevent MIME sniffing'),
                'rec' => I18n::t('Add the X-Content-Type-Options: nosniff header.'),
            ],
            'referrer-policy' => [
                'label' => 'Referrer-Policy',
                'points' => 10,
                'severity' => 'low',
                'title' => I18n::t('Set a referrer policy'),
                'rec' => I18n::t('Add the Referrer-Policy: strict-origin-when-cross-origin header.'),
            ],
            'permissions-policy' => [
                'label' => 'Permissions-Policy',
                'points' => 10,
                'severity' => 'low',
                'title' => I18n::t('Restrict sensitive browser features'),
                'rec' => I18n::t('Add the Permissions-Policy: camera=(), microphone=(), geolocation=() header.'),
            ],
        ];

        $score = 0;
        $headersFound = [];
        $checks = [];
        $recommendations = [];

        foreach ($rules as $key => $rule) {
            $val = $h[$key] ?? '';
            $present = $val !== '';
            $earned = $present ? (int) $rule['points'] : 0;
            if ($present) {
                $headersFound[$key] = $val;
                $score += $earned;
            } else {
                $recommendations[] = [
                    'header' => $rule['label'],
                    'severity' => $rule['severity'],
                    'title' => $rule['title'],
                    'recommendation' => $rule['rec'],
                ];
            }
            $checks[] = [
                'header' => $rule['label'],
                'present' => $present,
                'value' => $present ? $val : I18n::t('Not found'),
                'points' => $earned,
                'max_points' => (int) $rule['points'],
            ];
        }

        // HTTP -> HTTPS redirect (5 pts)
        $httpsPoints = ($httpsRedirect || $isLocalDev) ? 5 : 0;
        $score += $httpsPoints;
        $checks[] = [
            'header' => 'HTTP -> HTTPS Redirect',
            'present' => $httpsRedirect,
            'value' => $httpsRedirect ? I18n::t('Active (301/308 to HTTPS)') : I18n::t('No HTTP to HTTPS redirect detected yet'),
            'points' => $httpsPoints,
            'max_points' => 5,
        ];
        if (!$httpsRedirect && !$isLocalDev) {
            $recommendations[] = [
                'header' => 'HTTP -> HTTPS Redirect',
                'severity' => 'high',
                'title' => I18n::t('Force an HTTP to HTTPS redirect'),
                'recommendation' => I18n::t('Configure a permanent 301 redirect from http:// to https:// on the web server / CDN.'),
            ];
        }

        // TLS certificate check & SSL expiry recommendation
        if ($tlsInfo !== null) {
            if (empty($tlsInfo['ok'])) {
                $recommendations[] = [
                    'header' => I18n::t('SSL/TLS certificate'),
                    'severity' => 'high',
                    'title' => I18n::t('Check the SSL/TLS certificate'),
                    'recommendation' => I18n::t('TLS connection failed or the certificate is invalid: ') . (string) ($tlsInfo['error'] ?? I18n::t('unknown')),
                ];
            } elseif (isset($tlsInfo['days_remaining']) && (int) $tlsInfo['days_remaining'] < 0) {
                $score = max(0, $score - 25);
                $recommendations[] = [
                    'header' => I18n::t('SSL/TLS certificate'),
                    'severity' => 'critical',
                    'title' => I18n::t('SSL/TLS certificate expired'),
                    'recommendation' => I18n::t('The TLS certificate has expired. Renew the certificate immediately.'),
                ];
            } elseif (isset($tlsInfo['days_remaining']) && (int) $tlsInfo['days_remaining'] <= 14) {
                $recommendations[] = [
                    'header' => I18n::t('SSL/TLS certificate'),
                    'severity' => 'medium',
                    'title' => I18n::t('SSL/TLS certificate expires soon'),
                    'recommendation' => I18n::t('The TLS certificate expires in :n days. Schedule automatic renewal.', ['n' => (int) $tlsInfo['days_remaining']]),
                ];
            }
        }

        $score = max(0, min(100, $score));
        $grade = self::scoreToGrade($score);

        return [
            'score' => $score,
            'grade' => $grade,
            'headers_found' => $headersFound,
            'checks' => $checks,
            'recommendations' => $recommendations,
        ];
    }

    public static function scoreToGrade(int $score): string
    {
        if ($score >= 90) {
            return 'A';
        }
        if ($score >= 75) {
            return 'B';
        }
        if ($score >= 60) {
            return 'C';
        }
        if ($score >= 45) {
            return 'D';
        }
        return 'F';
    }

    /**
     * Fetch recent security audit history for a site.
     * @return list<array<string, mixed>>
     */
    public static function getHistory(int $siteId, int $limit = 15): array
    {
        return Database::fetchAll(
            'SELECT id, score, grade, https_redirect, ssl_expires_at, headers_json, recommendations_json, error_message, checked_at
             FROM security_audits WHERE site_id = ? ORDER BY checked_at DESC, id DESC LIMIT ?',
            [$siteId, max(1, min(50, $limit))]
        );
    }
}
