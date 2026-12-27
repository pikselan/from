<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Database;

/**
 * VitalsService — Core Web Vitals dari RUM (snippet From), tanpa cookie.
 * Rating mengikuti ambang resmi web.dev (good / needs improvement / poor).
 */
final class VitalsService
{
    public const METRICS = ['lcp' => 'LCP', 'cls' => 'CLS', 'inp' => 'INP', 'fcp' => 'FCP', 'ttfb' => 'TTFB'];

    public static function rating(string $metric, float $value): string
    {
        $thresholds = ['lcp' => [2500, 4000], 'cls' => [0.1, 0.25], 'inp' => [200, 500], 'fcp' => [1800, 3000], 'ttfb' => [800, 1800]];
        [$good, $poor] = $thresholds[$metric] ?? [1000, 3000];
        return $value <= $good ? 'good' : ($value <= $poor ? 'needs-improvement' : 'poor');
    }

    public static function record(int $siteId, string $metric, float $value, ?string $path, ?string $device): bool
    {
        $metric = strtolower($metric);
        if (!array_key_exists($metric, self::METRICS) || $value < 0 || $value > 600000) {
            return false;
        }
        Database::execute(
            'INSERT INTO web_vitals (site_id, metric, value, rating, path, device_type, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$siteId, $metric, round($value, 2), self::rating($metric, $value), $path !== null ? mb_substr($path, 0, 191) : null, $device, Database::nowUtc()]
        );
        return true;
    }

    /**
     * @return list<array{metric: string, label: string, samples: int, p75: float, good: int, needs_improvement: int, poor: int, rating: string}>
     */
    public static function summary(int $siteId, int $days = 30): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - (max(1, $days) * 86400));
        $rows = Database::fetchAll(
            'SELECT metric, value, rating FROM web_vitals WHERE site_id = ? AND created_at >= ? ORDER BY id ASC',
            [$siteId, $since]
        );
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row['metric']][] = $row;
        }
        $out = [];
        foreach (self::METRICS as $metric => $label) {
            $samples = $grouped[$metric] ?? [];
            $count = count($samples);
            $values = array_map(static fn(array $r): float => (float) $r['value'], $samples);
            sort($values);
            $p75 = $count > 0 ? $values[(int) floor(($count - 1) * 0.75)] : 0.0;
            $good = $needs = $poor = 0;
            foreach ($samples as $sample) {
                match ((string) $sample['rating']) {
                    'good' => $good++,
                    'poor' => $poor++,
                    default => $needs++,
                };
            }
            $out[] = [
                'metric' => $metric,
                'label' => $label,
                'samples' => $count,
                'p75' => round($p75, 2),
                'good' => $good,
                'needs_improvement' => $needs,
                'poor' => $poor,
                'rating' => $count > 0 ? self::rating($metric, $p75) : 'unknown',
            ];
        }
        return $out;
    }
}
