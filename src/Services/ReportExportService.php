<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Brand;
use From\Core\Chart;
use From\Core\I18n;

/**
 * ReportExportService — menyusun laporan bulanan menjadi satu lembar SVG
 * berukuran cetak A4 landscape (1600×1131) yang bisa diunduh sebagai SVG
 * maupun dirasterisasi menjadi JPG di browser (canvas.drawImage).
 *
 * Tidak ada layanan pihak ketiga: seluruh grafik berasal dari Chart dan data
 * milik instalasi ini.
 */
final class ReportExportService
{
    public const WIDTH = 1240;
    public const HEIGHT = 1754;

    private const MARGIN = 24;
    private const COLS = 2;
    private const ROWS = 6;
    private const GAP = 12;

    private const COUNTRY_NAMES = [
        'ID' => 'Indonesia', 'SG' => 'Singapore', 'MY' => 'Malaysia', 'US' => 'United States',
        'GB' => 'United Kingdom', 'DE' => 'Germany', 'NL' => 'Netherlands', 'JP' => 'Japan', 'KR' => 'South Korea',
        'CN' => 'China', 'IN' => 'India', 'AU' => 'Australia', 'CA' => 'Canada', 'FR' => 'France',
        'RU' => 'Russia', 'BR' => 'Brazil', 'TH' => 'Thailand', 'VN' => 'Vietnam', 'PH' => 'Philippines',
        'SA' => 'Saudi Arabia', 'AE' => 'UAE', 'TR' => 'Turkey', 'ES' => 'Spain', 'IT' => 'Italy',
    ];

    /**
     * @param array<string, mixed> $report
     * @param array<string, mixed>|null $activeSite
     */
    public static function visual(array $report, ?array $activeSite): string
    {
        $period = $report['period'];
        $summary = $report['summary'];
        $appName = Brand::short();
        $domain = (string) ($activeSite['domain'] ?? I18n::t('no domain yet'));
        $w = self::WIDTH;
        $m = self::MARGIN;

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . self::HEIGHT . '" viewBox="0 0 ' . $w . ' ' . self::HEIGHT . '">';
        $svg .= '<rect width="100%" height="100%" fill="#ffffff"/>';
        $svg .= '<defs><style>text{font-family:\'Helvetica Neue\',Helvetica,Arial,sans-serif;}</style></defs>';

        // ------------------------------------------------------------------ header
        $svg .= self::text(self::e($appName), $m, 44, 26, '#0f172a', '700');
        $svg .= self::text(self::e(Brand::TAGLINE . ' · ' . I18n::t('Monthly report (A4 portrait)')), $m, 64, 12, '#64748b');
        $svg .= self::text(self::e((string) $period['label']), $w - $m, 46, 24, '#0f172a', '700', 'end');
        $svg .= self::text(self::e($domain), $w - $m, 66, 12, '#64748b', '400', 'end');
        $svg .= '<line x1="' . $m . '" y1="82" x2="' . ($w - $m) . '" y2="82" stroke="#e2e8f0" stroke-width="1"/>';

        // ------------------------------------------------------------------ KPI strip
        $kpiTop = 94;
        $kpiHeight = 54;
        $kpiData = [
            [I18n::t('Pageviews'), self::num((int) $summary['pageviews'])],
            [I18n::t('Unique visitors'), self::num((int) $summary['unique_visitors'])],
            [I18n::t('Sessions'), self::num((int) $summary['sessions'])],
            [I18n::t('Pages/session'), (string) $summary['pages_per_session']],
            [I18n::t('Avg. duration'), self::duration((int) $summary['avg_duration_sec'])],
            [I18n::t('404 pages'), self::num((int) $summary['not_found'])],
            [I18n::t('Bot hits'), self::num((int) $summary['bots'])],
        ];
        $kpiWidth = ($w - 2 * $m - 6 * 8) / 7;
        foreach ($kpiData as $index => $kpi) {
            $x = $m + $index * ($kpiWidth + 8);
            $svg .= '<rect x="' . self::n($x) . '" y="' . $kpiTop . '" width="' . self::n($kpiWidth) . '" height="' . $kpiHeight . '" rx="8" fill="#f8fafc" stroke="#e2e8f0"/>';
            $svg .= self::text(self::e(mb_strtoupper($kpi[0])), self::n($x + 10), $kpiTop + 20, 9, '#94a3b8', '600');
            $svg .= self::text(self::e($kpi[1]), self::n($x + 10), $kpiTop + 42, 18, '#0f172a', '700');
        }

        // ------------------------------------------------------------------ panels
        $gridTop = $kpiTop + $kpiHeight + 12;
        $footerSpace = 22;
        $panelWidth = ($w - 2 * $m - (self::COLS - 1) * self::GAP) / self::COLS;
        $panelHeight = (self::HEIGHT - $gridTop - $footerSpace - (self::ROWS - 1) * self::GAP) / self::ROWS;

        $localeRows = [];
        foreach ($report['locales'] as $row) {
            $code = strtoupper((string) $row['code']);
            $localeRows[] = [
                'label' => self::flag($code) . ' ' . I18n::t(self::COUNTRY_NAMES[$code] ?? ($code === 'XX' ? 'Unknown' : $code)),
                'hits' => (int) $row['hits'],
            ];
        }
        $monthRows = array_map(static fn(array $r): array => [
            'label' => mb_substr((string) $r['label'], 0, 3) . ' ' . mb_substr((string) $r['label'], -2),
            'value' => (int) $r['pageviews'],
        ], $report['monthly_history']);
        $dayRows = [];
        foreach ($report['days_of_month'] as $row) {
            $dayRows[] = ['label' => (string) $row['day'], 'value' => (int) $row['pageviews']];
        }
        $hourRows = array_map(static fn(array $r): array => ['label' => sprintf('%02d', (int) $r['hour']), 'value' => (int) $r['pageviews']], $report['hours']);
        $dowRows = array_map(static fn(array $r): array => ['label' => (string) $r['weekday'], 'hits' => (int) $r['pageviews']], $report['days_of_week']);
        $durationRows = array_map(static fn(array $r): array => ['label' => (string) $r['label'], 'hits' => (int) $r['sessions']], $report['durations']);
        $statusRows = array_map(static fn(array $r): array => ['label' => (string) $r['label'], 'hits' => (int) $r['hits']], $report['http_status']);
        $pageRows = array_map(static fn(array $r): array => ['label' => (string) $r['path'], 'hits' => (int) $r['hits']], $report['pages_url']);
        $robotRows = array_map(static fn(array $r): array => ['label' => (string) $r['bot_name'], 'hits' => (int) $r['hits']], $report['robots']);

        $donut = static fn(string $title, string $subtitle, array $rows, string $labelKey, string $valueKey, int $maxRows): array => [
            'kind' => 'donut', 'title' => $title, 'sub' => $subtitle,
            'rows' => $rows, 'labelKey' => $labelKey, 'valueKey' => $valueKey, 'maxRows' => $maxRows,
        ];
        $chart = static fn(string $title, string $subtitle, string $svg): array => ['kind' => 'svg', 'title' => $title, 'sub' => $subtitle, 'body' => $svg];
        $note = static fn(string $title, string $subtitle, string $message): array => ['kind' => 'note', 'title' => $title, 'sub' => $subtitle, 'body' => $message];

        $panels = [
            $chart(I18n::t('Monthly history'), I18n::t('pageviews, last 12 months'), Chart::bars($monthRows, 96)),
            $chart(I18n::t('Days of month'), I18n::t('daily pageview trend · day 1–') . count($dayRows), Chart::area($dayRows, 100)),
            $chart(I18n::t('Hours (UTC)'), I18n::t('24-hour distribution'), Chart::bars($hourRows, 96)),
            $donut(I18n::t('Devices'), I18n::t('device types'), $report['devices'], 'label', 'hits', 5),
            $donut(I18n::t('Operating systems'), I18n::t('operating systems'), $report['os'], 'label', 'hits', 5),
            $chart(I18n::t('Browsers'), I18n::t('top browsers'), Chart::hbars($report['browsers'], 'label', 'hits', 6)),
            empty($report['locales'])
                ? $note(I18n::t('Locales (TOP 25)'), I18n::t('visitor countries'), I18n::t('No country data for this period.'))
                : $chart(I18n::t('Locales (TOP 25)'), I18n::t('visitor countries'), Chart::hbars($localeRows, 'label', 'hits', 6)),
            empty($pageRows)
                ? $note(I18n::t('Pages-URL (TOP 25)'), I18n::t('most opened pages'), I18n::t('No pages recorded yet.'))
                : $chart(I18n::t('Pages-URL (TOP 25)'), I18n::t('most opened pages'), Chart::hbars($pageRows, 'label', 'hits', 6)),
            $chart(I18n::t('Connect to site from'), I18n::t('referral sources'), Chart::hbars($report['connect_from'], 'label', 'hits', 6)),
            $donut(I18n::t('HTTP status'), I18n::t('response codes'), $statusRows, 'label', 'hits', 5),
            empty($robotRows)
                ? $note(I18n::t('Robots / spiders'), I18n::t('respected bots'), I18n::t('No bots recorded in this period.'))
                : $chart(I18n::t('Robots / spiders'), I18n::t('respected bots'), Chart::hbars($robotRows, 'label', 'hits', 6)),
            self::closingPanel($report),
        ];

        foreach ($panels as $index => $panel) {
            $col = $index % self::COLS;
            $row = intdiv($index, self::COLS);
            $x = $m + $col * ($panelWidth + self::GAP);
            $y = $gridTop + $row * ($panelHeight + self::GAP);
            $svg .= '<rect x="' . self::n($x) . '" y="' . self::n($y) . '" width="' . self::n($panelWidth) . '" height="' . self::n($panelHeight) . '" rx="8" fill="#ffffff" stroke="#e2e8f0"/>';
            $svg .= self::text(self::e(mb_strtoupper((string) $panel['title'])), self::n($x + 16), self::n($y + 22), 11, '#475569', '700');
            $svg .= self::text(self::e((string) $panel['sub']), self::n($x + 16), self::n($y + 37), 9.5, '#94a3b8');

            $bodyY = $y + 46;
            $bodyH = $panelHeight - 58;
            if ($panel['kind'] === 'donut') {
                $size = (int) min(112, $bodyH);
                $svg .= Chart::embed(Chart::donut($panel['rows'], $panel['labelKey'], $panel['valueKey'], $size, $panel['maxRows']), (int) ($x + 16), (int) ($bodyY + 6), $size, $size);
                $svg .= '<g transform="translate(' . self::n($x + 16 + $size + 16) . ' ' . self::n($bodyY + 26) . ')">'
                    . self::legend($panel['rows'], $panel['labelKey'], $panel['valueKey'], $panel['maxRows'], (int) ($panelWidth - $size - 72))
                    . '</g>';
            } elseif ($panel['kind'] === 'note') {
                $svg .= self::text(self::e((string) $panel['body']), self::n($x + 16), self::n($bodyY + 28), 11, '#94a3b8');
            } else {
                $svg .= Chart::embed((string) $panel['body'], (int) ($x + 16), (int) $bodyY, (int) ($panelWidth - 32), (int) $bodyH);
            }
        }

        // ------------------------------------------------------------------ footer
        $footerY = self::HEIGHT - 12;
        $svg .= self::text(
            self::e(Brand::MICROCOPY['export']) . ' · ' . I18n::t('Generated') . ' ' . gmdate('Y-m-d H:i') . ' UTC · ' . I18n::t('raw data') . ' ' . (int) $period['retention_days'] . ' ' . I18n::t('days') . ' · ' . I18n::t('visitor IPs are never stored'),
            $m,
            $footerY,
            10,
            '#94a3b8'
        );
        $svg .= self::text(self::e(Brand::NAME), $w - $m, $footerY, 10, '#94a3b8', '400', 'end');

        return $svg . '</svg>';
    }

    /**
     * Panel penutup: keyphrase pencarian bila paket mengizinkan, jika tidak
     * sebaran hari dalam sepekan.
     *
     * @param array<string, mixed> $report
     */
    private static function closingPanel(array $report): array
    {
        $phrases = $report['search_keyphrases'] ?? [];
        if (!empty($report['plan_gates']['search']) && $phrases !== []) {
            $rows = array_map(static fn(array $r): array => ['label' => (string) $r['phrase'], 'hits' => (int) $r['hits']], $phrases);
            return ['kind' => 'svg', 'title' => I18n::t('Search keyphrases'), 'sub' => I18n::t('search keyphrases'), 'body' => Chart::hbars($rows, 'label', 'hits', 6)];
        }
        $rows = array_map(static fn(array $r): array => ['label' => (string) $r['weekday'], 'hits' => (int) $r['pageviews']], $report['days_of_week']);
        return ['kind' => 'svg', 'title' => I18n::t('Days of week'), 'sub' => I18n::t('pageviews per day'), 'body' => Chart::hbars($rows, 'label', 'hits', 7)];
    }

    /**
     * Mengirim lembar SVG ke browser. `$download = true` memaksa unduhan.
     */
    public static function emit(string $svg, string $fileName, bool $download): void
    {
        if (!str_starts_with($svg, '<?xml')) {
            $svg = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $svg;
        }
        header('Content-Type: image/svg+xml; charset=utf-8');
        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $fileName . '"');
        header('Content-Length: ' . (string) strlen($svg));
        header('Cache-Control: private, max-age=0, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $svg;
    }

    /**
     * Legenda teks di dalam SVG (Chart::legend menghasilkan HTML, bukan SVG).
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function legend(array $rows, string $labelKey, string $valueKey, int $maxRows, int $width): string
    {
        $rows = array_slice($rows, 0, $maxRows);
        $total = 0;
        foreach ($rows as $row) {
            $total += (int) ($row[$valueKey] ?? 0);
        }
        if ($total <= 0) {
            return '';
        }
        $out = '';
        foreach ($rows as $index => $row) {
            $value = (int) ($row[$valueKey] ?? 0);
            $percent = round(($value / $total) * 100, 1);
            $lineY = $index * 19;
            $out .= '<circle cx="4" cy="' . ($lineY - 4) . '" r="4" fill="' . Chart::PALETTE[$index % count(Chart::PALETTE)] . '"/>';
            $out .= self::text(self::e(mb_strimwidth((string) ($row[$labelKey] ?? ''), 0, 28, '…')), 18, $lineY, 12, '#334155');
            $out .= self::text(self::num($value) . ' · ' . $percent . '%', $width, $lineY, 11, '#64748b', '400', 'end');
        }
        return $out;
    }

    private static function flag(string $code): string
    {
        $code = strtoupper(preg_replace('/[^A-Za-z]/', '', $code) ?? '');
        if (strlen($code) !== 2 || $code === 'XX') {
            return '🏳';
        }
        return mb_chr(0x1F1E6 + ord($code[0]) - 65) . mb_chr(0x1F1E6 + ord($code[1]) - 65);
    }

    private static function duration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0d';
        }
        if ($seconds < 60) {
            return $seconds . ' sekon';
        }
        $minutes = intdiv($seconds, 60);
        $rest = $seconds % 60;
        return $rest === 0 ? $minutes . ' menit' : $minutes . 'm ' . $rest . 'd';
    }

    private static function num(int $value): string
    {
        return number_format($value, 0, ',', '.');
    }

    private static function text(string $content, int|float|string $x, int|float|string $y, int|float $size, string $fill, string $weight = '400', string $anchor = 'start'): string
    {
        return '<text x="' . self::n((float) $x) . '" y="' . self::n((float) $y) . '" font-size="' . $size
            . '" fill="' . $fill . '" font-weight="' . $weight . '"' . ($anchor !== 'start' ? ' text-anchor="' . $anchor . '"' : '') . '>'
            . $content . '</text>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function n(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
