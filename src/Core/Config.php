<?php

declare(strict_types=1);

namespace From\Core;

final class Config
{
    /** @var array<string, mixed> */
    private static array $values = [];

    /** @param array<string, mixed> $config */
    public static function init(array $config): void
    {
        self::$values = $config;
    }

    /**
     * Dot-notation getter e.g. Config::get('app.timezone', 'UTC')
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $segments = explode('.', $key);
        $current = self::$values;
        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }
        return $current;
    }

    /**
     * Runtime override using dot notation (used by CLI tooling and the automated test suite).
     * Never persisted — a fresh request re-reads config/config.php + config/local.php.
     */
    public static function set(string $key, mixed $value): void
    {
        $segments = explode('.', $key);
        $cursor = &self::$values;
        foreach ($segments as $segment) {
            if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }
            $cursor = &$cursor[$segment];
        }
        $cursor = $value;
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return self::$values;
    }

    /** @return array<string, mixed> */
    public static function plans(): array
    {
        $plans = self::get('plans', []);
        return is_array($plans) ? $plans : [];
    }

    /** @return array<string, mixed> */
    public static function plan(string $code): array
    {
        $plans = self::plans();
        return $plans[$code] ?? $plans['free'];
    }
}
