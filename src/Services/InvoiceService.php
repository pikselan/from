<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Database;
use From\Core\I18n;

/**
 * InvoiceService — pembuat PDF invoice/faktur sederhana (PDF 1.4, font Helvetica
 * bawaan) tanpa library eksternal. Cukup untuk bukti pembayaran A4 portrait.
 */
final class InvoiceService
{
    /**
     * @return array<string, mixed>|null
     */
    public static function payment(int $paymentId, int $ownerId): ?array
    {
        $row = Database::fetchOne(
            'SELECT p.*, u.name AS customer_name, u.email AS customer_email, u.plan_code
             FROM payment_logs p JOIN users u ON u.id = p.user_id
             WHERE p.id = ? AND p.user_id = ?',
            [$paymentId, $ownerId]
        );
        return $row ?? null;
    }

    /** Nomor invoice deterministik: FROM-YYYYMM-XXXX. */
    public static function number(array $payment): string
    {
        return 'FROM-' . substr((string) ($payment['created_at'] ?? gmdate('Y-m-d')), 0, 7) . '-' . str_pad((string) (int) $payment['id'], 4, '0', STR_PAD_LEFT);
    }

    public static function render(array $payment): string
    {
        $appName = SettingsService::appName();
        $currency = (string) (SettingsService::get('payment.currency') ?? 'IDR');
        $amount = number_format((float) $payment['amount'], 0, ',', '.');
        $status = strtoupper((string) $payment['status']);
        $lines = [
            [$appName, 20, 770, 16, 'B'],
            [I18n::t('Subscription payment invoice'), 20, 750, 10, ''],
            ['', 20, 0, 0, ''],
            [I18n::t('Invoice number'), 20, 710, 10, ''],
            [self::number($payment), 150, 710, 10, 'B'],
            [I18n::t('Date'), 20, 694, 10, ''],
            [substr((string) $payment['created_at'], 0, 19) . ' UTC', 150, 694, 10, ''],
            [I18n::t('Status'), 20, 678, 10, ''],
            [$status, 150, 678, 10, 'B'],
            ['', 20, 0, 0, ''],
            [I18n::t('Customer'), 20, 644, 10, 'B'],
            [(string) $payment['customer_name'] . ' <' . (string) $payment['customer_email'] . '>', 20, 630, 10, ''],
            ['', 20, 0, 0, ''],
            [I18n::t('Plan'), 20, 600, 10, 'B'],
            [ucfirst((string) $payment['plan_code']), 20, 586, 10, ''],
            [I18n::t('Method'), 220, 600, 10, 'B'],
            [(string) ($payment['payment_method'] ?? '-'), 220, 586, 10, ''],
            [I18n::t('Reference'), 420, 600, 10, 'B'],
            [(string) ($payment['reference_id'] ?? '-'), 420, 586, 10, ''],
            ['', 20, 0, 0, ''],
            [I18n::t('Amount'), 20, 540, 12, 'B'],
            [$currency . ' ' . $amount, 20, 520, 14, 'B'],
            ['', 20, 0, 0, ''],
            [I18n::t('Notes'), 20, 480, 9, ''],
            [mb_substr((string) ($payment['notes'] ?? '-'), 0, 110), 20, 466, 9, ''],
            ['', 20, 0, 0, ''],
            [I18n::t('Document generated automatically by ') . $appName . I18n::t(' — not an official tax receipt.'), 20, 120, 8, ''],
            [SettingsService::appUrl(), 20, 106, 8, ''],
        ];

        $content = "0.94 0.95 0.96 rg\n0 760 595 82 re f\n";
        foreach ($lines as $line) {
            [$text, $x, $y, $size, $weight] = $line;
            $text = (string) $text;
            if ($text === '' || $size === 0) {
                continue;
            }
            $font = $weight === 'B' ? 'F2' : 'F1';
            $color = ($y > 750) ? "0.02 0.59 0.41 rg\n" : "0.09 0.11 0.16 rg\n";
            $content .= $color . 'BT /' . $font . ' ' . $size . ' Tf 1 0 0 1 ' . $x . ' ' . $y . ' Tm (' . self::escape($text) . ") Tj ET\n";
        }

        $objects = [];
        $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> /Contents 4 0 R >>';
        $objects[] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "endstream";
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= 'xref' . "\n" . '0 ' . (count($objects) + 1) . "\n" . "0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= str_pad((string) $offset, 10, '0', STR_PAD_LEFT) . " 00000 n \n";
        }
        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . ' /Root 1 0 R >>' . "\n" . 'startxref' . "\n" . $xrefOffset . "\n" . '%%EOF';
        return $pdf;
    }

    public static function emit(array $payment): void
    {
        $pdf = self::render($payment);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . self::number($payment) . '.pdf"');
        header('Content-Length: ' . (string) strlen($pdf));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $pdf;
    }

    private static function escape(string $text): string
    {
        $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
        return preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    }
}
