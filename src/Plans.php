<?php
declare(strict_types=1);

namespace From;

final class Plans
{
    public static function all(): array
    {
        return require dirname(__DIR__) . '/config/plans.php';
    }

    public static function get(string $code): array
    {
        $all = self::all();
        return $all[$code] ?? $all['free'];
    }

    public static function allows(string $code, string $feature): bool
    {
        $p = self::get($code);
        if (array_key_exists($feature, $p)) {
            return (bool) $p[$feature];
        }
        return in_array($feature, $p['features'] ?? [], true);
    }

    public static function dimensions(string $code): array
    {
        return self::get($code)['dimensions'] ?? [];
    }

    public static function isDowngrade(string $from, string $to): bool
    {
        $order = ['free' => 0, 'starter' => 1, 'premium' => 2];
        return ($order[$to] ?? 0) < ($order[$from] ?? 0);
    }
}
