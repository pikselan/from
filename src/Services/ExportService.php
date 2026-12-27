<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\I18n;

/**
 * Pure-PHP Analytics Export Service (CSV for Starter & Premium; OOXML .xlsx for Premium).
 * Zero external Composer dependencies required.
 */
final class ExportService
{
    /**
     * Build CSV string for site daily analytics.
     * Enforces Starter/Premium plan gate.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $plan
     */
    public static function buildCsv(array $site, array $plan, string $fromDate, string $toDate): string
    {
        if (empty($plan['export_csv'])) {
            throw new \DomainException(I18n::t('CSV export is available on the Starter and Premium plans.'));
        }

        $tz = (string) ($site['timezone'] ?? 'Asia/Jakarta');
        $retentionDays = (int) ($plan['retention_days'] ?? 14);
        $resolved = AnalyticsService::resolveDateRange('custom', $fromDate, $toDate, $tz, $retentionDays);
        $trend = AnalyticsService::getDailyTrendForExport($site, $plan, $resolved['from'], $resolved['to']);

        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            throw new \RuntimeException(I18n::t('Unable to allocate the CSV memory buffer.'));
        }

        // UTF-8 BOM for seamless Microsoft Excel Indonesian character support
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['tanggal', 'unique_visitors', 'pageviews', 'sessions', 'bounce_rate_pct', 'avg_duration_sec']);
        foreach ($trend as $row) {
            fputcsv($fh, [
                $row['date'],
                $row['unique_visitors'],
                $row['pageviews'],
                $row['sessions'],
                $row['bounce_rate'],
                $row['avg_duration_sec'],
            ]);
        }

        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }

    /**
     * Build valid pure-PHP Office Open XML .xlsx binary workbook for Premium plan.
     * Sheet 1: Ringkasan Harian (Daily KPIs)
     * Sheet 2: Top Dimensi (Pages, Referrers, Countries, Devices)
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $plan
     */
    public static function buildXlsxBytes(array $site, array $plan, string $fromDate, string $toDate): string
    {
        if (empty($plan['export_xlsx'])) {
            throw new \DomainException(I18n::t('Excel (.xlsx) export is available on the Premium plan only.'));
        }

        $analytics = AnalyticsService::getSiteAnalytics($site, $plan, 'custom', $fromDate, $toDate);
        $safeDomain = preg_replace('/[^a-zA-Z0-9.\-]/', '_', (string) $site['domain']) ?? 'site';

        $sheet1Rows = [
            ['Tanggal', 'Unique Visitors', 'Pageviews', 'Sessions', 'Bounce Rate (%)', 'Rata-rata Durasi (detik)'],
        ];
        foreach ($analytics['trend'] as $t) {
            $sheet1Rows[] = [
                $t['date'],
                (int) $t['unique_visitors'],
                (int) $t['pageviews'],
                (int) $t['sessions'],
                (float) $analytics['kpis']['bounce_rate'],
                (int) $t['avg_duration_sec'],
            ];
        }

        $sheet2Rows = [
            [I18n::t('Dimension type'), I18n::t('Value'), 'Hits', 'Unique Visitors'],
        ];
        $dimLabels = [
            'page' => I18n::t('Page'),
            'referrer' => 'Referrer',
            'country' => I18n::t('Country'),
            'city' => I18n::t('City'),
            'device' => I18n::t('Device'),
            'browser' => 'Browser',
            'os' => I18n::t('Operating system'),
            'utm_source' => 'UTM Source',
            'event' => 'Custom Event',
            '404_path' => I18n::t('404 page'),
        ];
        foreach ($dimLabels as $key => $label) {
            foreach (($analytics['dimensions'][$key] ?? []) as $item) {
                $sheet2Rows[] = [
                    $label,
                    (string) $item['value'],
                    (int) $item['hits'],
                    (int) $item['unique_visitors'],
                ];
            }
        }

        $files = [
            '[Content_Types].xml' => self::xlsxContentTypesXml(),
            '_rels/.rels' => self::xlsxRootRelsXml(),
            'xl/workbook.xml' => self::xlsxWorkbookXml('Ringkasan Harian', 'Top Dimensi'),
            'xl/_rels/workbook.xml.rels' => self::xlsxWorkbookRelsXml(),
            'xl/styles.xml' => self::xlsxStylesXml(),
            'xl/worksheets/sheet1.xml' => self::xlsxWorksheetXml($sheet1Rows),
            'xl/worksheets/sheet2.xml' => self::xlsxWorksheetXml($sheet2Rows),
        ];

        return self::buildZipArchive($files);
    }

    /**
     * Build downloadable filename safely.
     */
    public static function buildFilename(string $domain, string $fromDate, string $toDate, string $ext): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9.\-]/', '_', $domain) ?? 'site';
        return sprintf('from-analytics-%s_%s_%s.%s', $clean, $fromDate, $toDate, $ext);
    }

    private static function xlsxContentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>';
    }

    private static function xlsxRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private static function xlsxWorkbookXml(string $sheet1Name, string $sheet2Name): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>'
            . '<sheet name="' . self::xmlEsc($sheet1Name) . '" sheetId="1" r:id="rId1"/>'
            . '<sheet name="' . self::xmlEsc($sheet2Name) . '" sheetId="2" r:id="rId2"/>'
            . '</sheets>'
            . '</workbook>';
    }

    private static function xlsxWorkbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private static function xlsxStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '</styleSheet>';
    }

    /**
     * @param list<list<int|float|string>> $rows
     */
    private static function xlsxWorksheetXml(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>';

        foreach ($rows as $rIdx => $row) {
            $rowNum = $rIdx + 1;
            $xml .= '<row r="' . $rowNum . '">';
            foreach ($row as $cIdx => $val) {
                $cellRef = self::colLetter($cIdx) . $rowNum;
                $styleAttr = $rowNum === 1 ? ' s="1"' : '';
                if (is_int($val) || is_float($val)) {
                    $xml .= '<c r="' . $cellRef . '"' . $styleAttr . '><v>' . $val . '</v></c>';
                } else {
                    $xml .= '<c r="' . $cellRef . '"' . $styleAttr . ' t="inlineStr"><is><t>' . self::xmlEsc((string) $val) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }

        $xml .= '</sheetData></worksheet>';
        return $xml;
    }

    private static function colLetter(int $zeroBased): string
    {
        $letter = '';
        $n = $zeroBased;
        do {
            $letter = chr(65 + ($n % 26)) . $letter;
            $n = intdiv($n, 26) - 1;
        } while ($n >= 0);
        return $letter;
    }

    private static function xmlEsc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Pure-PHP PKZIP archive builder (STORE method, works with or without ext-zip).
     * @param array<string, string> $files
     */
    private static function buildZipArchive(array $files): string
    {
        $localData = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        foreach ($files as $name => $content) {
            $nameLen = strlen($name);
            $size = strlen($content);
            $crc = crc32($content);
            $dosTime = 0;
            $dosDate = (45 << 9) | (1 << 5) | 1; // 2025-01-01 valid DOS date

            // Local file header
            $lh = pack(
                'VvvvvvVVVvv',
                0x04034b50,
                20,
                0,
                0,
                $dosTime,
                $dosDate,
                $crc,
                $size,
                $size,
                $nameLen,
                0
            ) . $name . $content;

            // Central directory header
            $cd = pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                0,
                0,
                $dosTime,
                $dosDate,
                $crc,
                $size,
                $size,
                $nameLen,
                0,
                0,
                0,
                0,
                0,
                $offset
            ) . $name;

            $localData .= $lh;
            $centralDir .= $cd;
            $offset += strlen($lh);
            $count++;
        }

        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            $count,
            $count,
            strlen($centralDir),
            strlen($localData),
            0
        );

        return $localData . $centralDir . $eocd;
    }
}
