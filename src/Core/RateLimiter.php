<?php

declare(strict_types=1);

namespace From\Core;

/**
 * Database-backed atomic sliding-window rate limiter (prevents small-file explosion).
 */
final class RateLimiter
{
    /**
     * Check and consume 1 hit for key within windowSeconds.
     * @return array{allowed: bool, hits: int, limit: int, retry_after: int}
     */
    public static function attempt(string $namespace, string $identifier, int $limit, int $windowSeconds = 60): array
    {
        $now = time();
        $windowStart = intdiv($now, $windowSeconds) * $windowSeconds;
        $retryAfter = max(1, ($windowStart + $windowSeconds) - $now);
        $bucketKey = $namespace . ':' . substr(hash('sha256', $identifier), 0, 40);
        $expiresAt = $windowStart + ($windowSeconds * 2);

        try {
            $hits = Database::hitRateLimitBucket($bucketKey, $windowStart, $expiresAt);
        } catch (\Throwable $e) {
            Logger::warning('ratelimit', 'Rate limiter DB error (failing open)', ['error' => $e->getMessage()]);
            return [
                'allowed' => true,
                'hits' => 1,
                'limit' => $limit,
                'retry_after' => 0,
            ];
        }

        return [
            'allowed' => $hits <= $limit,
            'hits' => $hits,
            'limit' => $limit,
            'retry_after' => $retryAfter,
        ];
    }

    /**
     * Clean expired rate-limit buckets (called by cron retention task).
     */
    public static function pruneExpired(): int
    {
        return Database::execute('DELETE FROM rate_limits WHERE expires_at < ?', [time()]);
    }
}
