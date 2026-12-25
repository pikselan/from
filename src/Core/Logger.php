<?php

declare(strict_types=1);

namespace From\Core;

/**
 * Efficient rotating & compressed file logger (avoids thousands of small files per user).
 * Writes one log file per channel in storage/logs/{channel}.log with automatic rotation + gzip.
 */
final class Logger
{
    private const MAX_BYTES = 2097152; // 2 MB before rotation
    private const MAX_ROTATED = 5;

    /** @param array<string, mixed> $context */
    public static function info(string $channel, string $message, array $context = []): void
    {
        self::write($channel, 'INFO', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function warning(string $channel, string $message, array $context = []): void
    {
        self::write($channel, 'WARNING', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function error(string $channel, string $message, array $context = []): void
    {
        self::write($channel, 'ERROR', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function write(string $channel, string $level, string $message, array $context = []): void
    {
        $safeChannel = preg_replace('/[^a-z0-9_\-]/i', '', $channel) ?: 'app';
        $logDir = (string) Config::get('app.storage_dir') . '/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0750, true);
        }

        $file = $logDir . '/' . $safeChannel . '.log';
        if (is_file($file) && filesize($file) >= self::MAX_BYTES) {
            self::rotate($file);
        }

        $entry = sprintf(
            "[%s UTC] [%s] %s%s\n",
            gmdate('Y-m-d H:i:s'),
            strtoupper($level),
            $message,
            $context !== [] ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ''
        );

        @file_put_contents($file, $entry, FILE_APPEND | LOCK_EX);
    }

    private static function rotate(string $file): void
    {
        $dir = dirname($file);
        $base = basename($file, '.log');
        $timestamp = gmdate('Ymd_His');
        $rotatedRaw = $dir . '/' . $base . '-' . $timestamp . '.log';

        if (!@rename($file, $rotatedRaw)) {
            return;
        }

        if (function_exists('gzencode')) {
            $content = @file_get_contents($rotatedRaw);
            if ($content !== false) {
                $gz = @gzencode($content, 6);
                if ($gz !== false) {
                    @file_put_contents($rotatedRaw . '.gz', $gz, LOCK_EX);
                    @unlink($rotatedRaw);
                }
            }
        }

        $pattern = $dir . '/' . $base . '-*.log*';
        $files = glob($pattern) ?: [];
        usort($files, static fn(string $a, string $b): int => strcmp($b, $a));
        foreach (array_slice($files, self::MAX_ROTATED) as $old) {
            @unlink($old);
        }
    }
}
