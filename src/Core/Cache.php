<?php

declare(strict_types=1);

namespace From\Core;

/**
 * Lightweight bounded TTL read-only cache in storage/cache/.
 */
final class Cache
{
    private static function path(string $namespace, string $key): string
    {
        $dir = (string) Config::get('app.storage_dir') . '/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $hash = hash('sha256', $namespace . ':' . $key);
        return $dir . '/' . preg_replace('/[^a-z0-9_\-]/i', '', $namespace) . '_' . substr($hash, 0, 24) . '.json';
    }

    public static function get(string $namespace, string $key): mixed
    {
        $file = self::path($namespace, $key);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload) || !isset($payload['expires_at'])) {
            @unlink($file);
            return null;
        }
        if ((int) $payload['expires_at'] < time()) {
            @unlink($file);
            return null;
        }
        return $payload['data'] ?? null;
    }

    public static function set(string $namespace, string $key, mixed $value, int $ttlSeconds = 60): void
    {
        $file = self::path($namespace, $key);
        $payload = json_encode([
            'expires_at' => time() + max(1, $ttlSeconds),
            'data' => $value,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload !== false) {
            @file_put_contents($file, $payload, LOCK_EX);
        }
    }

    public static function delete(string $namespace, string $key): void
    {
        $file = self::path($namespace, $key);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    public static function clearNamespace(string $namespace): void
    {
        $dir = (string) Config::get('app.storage_dir') . '/cache';
        $prefix = preg_replace('/[^a-z0-9_\-]/i', '', $namespace) . '_';
        foreach (glob($dir . '/' . $prefix . '*.json') ?: [] as $file) {
            @unlink($file);
        }
    }

    public static function pruneExpired(): int
    {
        $dir = (string) Config::get('app.storage_dir') . '/cache';
        if (!is_dir($dir)) {
            return 0;
        }
        $removed = 0;
        $now = time();
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $raw = @file_get_contents($file);
            $payload = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($payload) || !isset($payload['expires_at']) || (int) $payload['expires_at'] < $now) {
                @unlink($file);
                $removed++;
            }
        }
        return $removed;
    }
}
