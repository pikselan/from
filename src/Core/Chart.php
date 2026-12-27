<?php

declare(strict_types=1);

namespace From\Core;

/**
 * Chart — pembuat grafik SVG murni (tanpa dependensi JS/CDN).
 *
 * Semua output berupa string SVG sederhana (rect, path, circle, text) sehingga:
 *  - ringan untuk halaman laporan yang padat,
 *  - dapat diskalakan ke gambar JPG di browser (canvas.drawImage dari data SVG),
 *  - dan aman dipakai di halaman cetak karena tidak memuat resource eksternal.
 *
 * Sistem koordinat horizontal memakai lebar tetap BASE_W agar teks label tidak
 * gepeng saat SVG direntangkan mengikuti lebar panel (preserveAspectRatio=none).
 */
final class Chart
{
    public const PALETTE = ['#059669', '#0ea5e9', '#8b5cf6', '#f59e0b', '#ef4444', '#14b8a6', '#6366f1', '#64748b'];

    private const BASE_W = 320;

    /**
     * Batang vertikal (mis. monthly history, hours, days of month).
     *
     * @param list<array{label?: string, value: int, hint?: string}> $rows
     */
    public static function bars(array $rows, int $height = 90, bool $showLabels = true): string
    {
        $count = count($rows);
        if ($count === 0) {
            return self::emptyState($height);
        }
        $max = max(1, ...array_map(static fn(array $r): int => (int) $r['value'], $rows));
        $slot = self::BASE_W / $count;
        $barWidth = max(3.0, $slot * 0.62);
        $labelSpace = $showLabels ? 14 : 0;
        $plotHeight = max(8, $height - $labelSpace);
        $svg = '<svg viewBox="0 0 ' . self::BASE_W . ' ' . $height . '" preserveAspectRatio="none" class="w-full" style="display:block;height:' . $height . 'px" role="img">';
        foreach ($rows as $index => $row) {
            $value = (int) $row['value'];
            $barHeight = $max > 0 ? ($value / $max) * ($plotHeight - 6) : 0;
            $x = $index * $slot + ($slot - $barWidth) / 2;
            $y = $plotHeight - $barHeight;
            $color = $value === 0 ? '#cbd5e1' : ($value === $max ? '#047857' : '#10b981');
            $title = trim(($row['label'] ?? '') . ': ' . number_format($value, 0, ',', '.') . ($row['hint'] ?? ''));
            $svg .= '<rect x="' . self::n($x) . '" y="' . self::n($y) . '" width="' . self::n($barWidth) . '" height="' . self::n(max(2.0, $barHeight)) . '" rx="2" fill="' . $color . '"><title>' . self::e($title) . '</title></rect>';
        }
        if ($showLabels && $count <= 13) {
            foreach ($rows as $index => $row) {
                $value = (int) $row['value'];
                if ($value === 0) {
                    continue;
                }
                $barTop = $plotHeight - ($max > 0 ? ($value / $max) * ($plotHeight - 6) : 0);
                $svg .= '<text x="' . self::n($index * $slot + $slot / 2) . '" y="' . self::n(max(7, $barTop - 2)) . '" font-size="7" text-anchor="middle" fill="#334155" fill-opacity="0.85">' . self::e(number_format($value, 0, ',', '.')) . '</text>';
            }
        }
        if ($showLabels) {
            $step = max(1, (int) ceil($count / 9));
            $labelIndexes = [];
            for ($i = 0; $i < $count; $i += $step) {
                $labelIndexes[] = $i;
            }
            if (!in_array($count - 1, $labelIndexes, true)) {
                if (count($labelIndexes) > 1 && $count - 1 - end($labelIndexes) < $step) {
                    array_pop($labelIndexes);
                }
                $labelIndexes[] = $count - 1;
            }
            foreach ($rows as $index => $row) {
                if (($row['label'] ?? '') === '' || !in_array($index, $labelIndexes, true)) {
                    continue;
                }
                $anchor = 'middle';
                $labelX = $index * $slot + $slot / 2;
                if ($count > 1 && $index === 0) {
                    $anchor = 'start';
                    $labelX = 1;
                } elseif ($count > 1 && $index === $count - 1) {
                    $anchor = 'end';
                    $labelX = self::BASE_W - 1;
                }
                $svg .= '<text x="' . self::n($labelX) . '" y="' . ($height - 4) . '" font-size="9" text-anchor="' . $anchor . '" fill="#94a3b8">' . self::e((string) $row['label']) . '</text>';
            }
        }
        return $svg . '</svg>';
    }

    /**
     * Batang horizontal dengan label & nilai (mis. OS, browsers, pages, locales).
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function hbars(array $rows, string $labelKey = 'label', string $valueKey = 'hits', int $maxRows = 8, bool $barsOnly = false): string
    {
        $rows = array_slice($rows, 0, $maxRows);
        if ($rows === []) {
            return self::emptyState(40);
        }
        $max = max(1, ...array_map(static fn(array $r): int => (int) ($r[$valueKey] ?? 0), $rows));
        $rowHeight = 22;
        $height = count($rows) * $rowHeight + 2;
        $trackX = 122;
        $trackWidth = 148;
        $valueWidth = $barsOnly ? 0 : 44;
        $trackWidth = self::BASE_W - $trackX - ($valueWidth > 0 ? $valueWidth + 6 : 0);
        $svg = '<svg viewBox="0 0 ' . self::BASE_W . ' ' . $height . '" preserveAspectRatio="none" class="w-full" style="display:block;height:' . $height . 'px" role="img">';
        foreach ($rows as $index => $row) {
            $value = (int) ($row[$valueKey] ?? 0);
            $width = $max > 0 ? ($value / $max) * $trackWidth : 0;
            $y = $index * $rowHeight;
            $svg .= '<rect x="' . $trackX . '" y="' . ($y + 3) . '" width="' . $trackWidth . '" height="' . ($rowHeight - 8) . '" rx="3" fill="#e2e8f0" fill-opacity="0.35"/>';
            if ($value > 0) {
                $svg .= '<rect x="' . $trackX . '" y="' . ($y + 3) . '" width="' . self::n(max(1.5, $width)) . '" height="' . ($rowHeight - 8) . '" rx="3" fill="' . self::PALETTE[$index % count(self::PALETTE)] . '"/>';
            }
            if (!$barsOnly) {
                $label = self::truncate((string) ($row[$labelKey] ?? ''), 19);
                $svg .= '<text x="0" y="' . ($y + 15) . '" font-size="11" fill="#0f172a" fill-opacity="0.84">' . self::e($label) . '</text>';
                $svg .= '<text x="' . self::BASE_W . '" y="' . ($y + 15) . '" font-size="11" text-anchor="end" fill="#334155" fill-opacity="0.9">' . self::e(number_format($value, 0, ',', '.')) . '</text>';
            }
        }
        return $svg . '</svg>';
    }

    /**
     * Donut chart + legenda ringkas di samping.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function donut(array $rows, string $labelKey = 'label', string $valueKey = 'hits', int $size = 104, int $maxRows = 6): string
    {
        $rows = array_slice($rows, 0, $maxRows);
        if ($rows === []) {
            return self::emptyState($size);
        }
        $total = 0;
        foreach ($rows as $row) {
            $total += (int) ($row[$valueKey] ?? 0);
        }
        if ($total <= 0) {
            return self::emptyState($size);
        }
        $radius = 40;
        $circumference = 2 * M_PI * $radius;
        $offset = 0.0;
        $svg = '<svg viewBox="0 0 100 100" style="display:block;height:' . $size . 'px;width:' . $size . 'px" class="shrink-0" role="img">';
        foreach ($rows as $index => $row) {
            $value = (int) ($row[$valueKey] ?? 0);
            if ($value <= 0) {
                continue;
            }
            $length = ($value / $total) * $circumference;
            $svg .= '<circle cx="50" cy="50" r="' . $radius . '" fill="none" stroke="' . self::PALETTE[$index % count(self::PALETTE)] . '" stroke-width="18"'
                . ' stroke-dasharray="' . self::n($length) . ' ' . self::n($circumference - $length) . '"'
                . ' stroke-dashoffset="' . self::n(-$offset) . '" transform="rotate(-90 50 50)">'
                . '<title>' . self::e((string) ($row[$labelKey] ?? '') . ': ' . number_format($value, 0, ',', '.')) . '</title></circle>';
            $offset += $length;
        }
        $svg .= '<text x="50" y="49" font-size="13" text-anchor="middle" fill="#0f172a" font-weight="700">' . self::e(self::compactNumber($total)) . '</text>';
        $svg .= '<text x="50" y="60" font-size="7" text-anchor="middle" fill="#94a3b8">total</text>';
        return $svg . '</svg>';
    }

    /**
     * Legenda warna untuk donut.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function legend(array $rows, string $labelKey = 'label', string $valueKey = 'hits', int $maxRows = 6): string
    {
        $rows = array_slice($rows, 0, $maxRows);
        $total = 0;
        foreach ($rows as $row) {
            $total += (int) ($row[$valueKey] ?? 0);
        }
        if ($total <= 0) {
            return '';
        }
        $html = '<ul class="min-w-0 flex-1 space-y-0.5">';
        foreach ($rows as $index => $row) {
            $value = (int) ($row[$valueKey] ?? 0);
            $percent = round(($value / $total) * 100, 1);
            $html .= '<li class="flex items-center gap-1.5 text-[10px] leading-tight">'
                . '<span class="h-1.5 w-1.5 shrink-0 rounded-full" style="background:' . self::PALETTE[$index % count(self::PALETTE)] . '"></span>'
                . '<span class="min-w-0 flex-1 truncate text-slate-600 dark:text-slate-300">' . self::e((string) ($row[$labelKey] ?? '')) . '</span>'
                . '<span class="shrink-0 tabular-nums text-slate-500 dark:text-slate-400">' . self::e(number_format($value, 0, ',', '.')) . '</span>'
                . '<span class="w-8 shrink-0 text-right tabular-nums text-slate-400 dark:text-slate-500">' . $percent . '%</span>'
                . '</li>';
        }
        return $html . '</ul>';
    }

    /**
     * Area/line chart untuk tren harian.
     *
     * @param list<array{label?: string, value: int}> $rows
     */
    public static function area(array $rows, int $height = 70): string
    {
        $count = count($rows);
        if ($count < 2) {
            return self::emptyState($height);
        }
        $max = max(1, ...array_map(static fn(array $r): int => (int) $r['value'], $rows));
        $points = [];
        foreach ($rows as $index => $row) {
            $x = ($index / ($count - 1)) * self::BASE_W;
            $y = 96 - (((int) $row['value'] / $max) * 90);
            $points[] = [round($x, 2), round($y, 2)];
        }
        $line = '';
        foreach ($points as $index => $point) {
            $line .= ($index === 0 ? 'M' : 'L') . $point[0] . ' ' . $point[1];
        }
        $area = $line . ' L' . self::BASE_W . ' 100 L0 100 Z';
        $svg = '<svg viewBox="0 0 ' . self::BASE_W . ' 100" preserveAspectRatio="none" class="w-full" style="display:block;height:' . $height . 'px" role="img">';
        $svg .= '<line x1="0" y1="96" x2="' . self::BASE_W . '" y2="96" stroke="#e2e8f0" stroke-width="1"/>';
        $svg .= '<path d="' . $area . '" fill="#059669" fill-opacity="0.15"/>';
        $svg .= '<path d="' . $line . '" fill="none" stroke="#059669" stroke-width="2" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>';
        $peakIndex = 0;
        $peakValue = -1;
        foreach ($rows as $i => $row) {
            if ((int) $row['value'] > $peakValue) {
                $peakValue = (int) $row['value'];
                $peakIndex = $i;
            }
        }
        if ($peakValue > 0) {
            $svg .= '<text x="' . $points[$peakIndex][0] . '" y="' . max(8, $points[$peakIndex][1] - 4) . '" font-size="7" text-anchor="middle" fill="#047857">' . self::e(number_format($peakValue, 0, ',', '.')) . '</text>';
        }
        foreach ($points as $index => $point) {
            if ($count > 31 && $index % 3 !== 0) {
                continue;
            }
            $svg .= '<circle cx="' . $point[0] . '" cy="' . $point[1] . '" r="2.2" fill="#047857"><title>'
                . self::e((string) ($rows[$index]['label'] ?? '') . ': ' . number_format((int) $rows[$index]['value'], 0, ',', '.'))
                . '</title></circle>';
        }
        return $svg . '</svg>';
    }

    /**
     * Bagian grafik mini di dalam lembar ekspor (SVG berdiri sendiri).
     * Mengubah SVG responsif menjadi SVG bersarang dengan ukuran tetap.
     */
    public static function embed(string $svg, int $x, int $y, int $width, int $height): string
    {
        if (!str_starts_with($svg, '<svg ')) {
            $label = trim(preg_replace('/\s+/', ' ', strip_tags($svg)) ?? 'Belum ada data');
            return '<text x="' . ($x + 6) . '" y="' . ($y + $height / 2 + 4) . '" font-size="12" fill="#94a3b8">'
                . self::e($label) . '</text>';
        }
        $clean = preg_replace('/\s(class|style|role)="[^"]*"/', '', $svg) ?? $svg;
        return preg_replace(
            '/^<svg /',
            '<svg x="' . $x . '" y="' . $y . '" width="' . $width . '" height="' . $height . '" ',
            $clean,
            1
        ) ?? $clean;
    }

    public static function emptyState(int $height): string
    {
        return '<div class="flex items-center justify-center text-[10px] text-slate-400" style="height:' . max(24, $height) . 'px">' . I18n::t('No data yet.') . '</div>';
    }

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private static function truncate(string $value, int $length): string
    {
        return mb_strlen($value) > $length ? mb_substr($value, 0, $length - 1) . '…' : $value;
    }

    private static function compactNumber(int $value): string
    {
        if ($value >= 1_000_000) {
            return round($value / 1_000_000, 1) . 'M';
        }
        if ($value >= 1_000) {
            return round($value / 1_000, 1) . 'k';
        }
        return (string) $value;
    }

    private static function n(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
