<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Logger;
use From\Core\I18n;
use From\Core\SsrfGuard;

/**
 * PaymentGatewayService — integrasi gateway otomatis (Midtrans Snap/charge)
 * dengan verifikasi signature webhook. Bila kredensial belum diisi, aplikasi
 * tetap berjalan pada mode manual (verifikasi admin).
 */
final class PaymentGatewayService
{
    public static function provider(): string
    {
        return strtolower((string) (SettingsService::get('payment.provider') ?? 'manual'));
    }

    public static function isAutomatic(): bool
    {
        $provider = self::provider();
        if ($provider === 'manual' || $provider === '') {
            return false;
        }
        return self::serverKey() !== '';
    }

    public static function serverKey(): string
    {
        $key = (string) (SettingsService::get('payment.api_key') ?? '');
        if ($key === '' && self::provider() === 'midtrans') {
            $key = (string) (SettingsService::get('payment.midtrans_server_key') ?? '');
        }
        return trim($key);
    }

    public static function isProduction(): bool
    {
        return (string) SettingsService::get('payment.midtrans_is_production', '0') === '1';
    }

    /**
     * Buat transaksi Midtrans (Snap). Mengembalikan token/redirect URL.
     * @param array{order_id: string, gross_amount: int, customer_name?: string, customer_email?: string, plan_code?: string} $order
     * @return array{ok: bool, token?: string, redirect_url?: string, error?: string, raw?: array<string, mixed>}
     */
    public static function createSnapTransaction(array $order): array
    {
        if (!self::isAutomatic()) {
            return ['ok' => false, 'error' => I18n::t('Automatic gateway is not active yet (the payment provider and server key are not configured).')];
        }
        $orderId = (string) ($order['order_id'] ?? '');
        $gross = (int) ($order['gross_amount'] ?? 0);
        if ($orderId === '' || $gross <= 0) {
            return ['ok' => false, 'error' => I18n::t('order_id and gross_amount are required.')];
        }
        $base = self::isProduction() ? 'https://app.midtrans.com' : 'https://app.sandbox.midtrans.com';
        $payload = [
            'transaction_details' => ['order_id' => $orderId, 'gross_amount' => $gross],
            'customer_details' => [
                'first_name' => mb_substr((string) ($order['customer_name'] ?? 'Pelanggan'), 0, 50),
                'email' => (string) ($order['customer_email'] ?? ''),
            ],
            'item_details' => [[
                'id' => (string) ($order['plan_code'] ?? 'plan'),
                'price' => $gross,
                'quantity' => 1,
                'name' => 'Langganan ' . ucfirst((string) ($order['plan_code'] ?? 'plan')),
            ]],
        ];

        $guard = SsrfGuard::validateUrl($base . '/snap/v1/transactions');
        if (empty($guard['ok'])) {
            return ['ok' => false, 'error' => I18n::t('The gateway was blocked by the SSRF guard.')];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json\r\nAuthorization: Basic " . base64_encode(self::serverKey() . ':') . "\r\n",
                'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'timeout' => 15,
                'ignore_errors' => true,
            ],
        ]);
        $response = @file_get_contents($base . '/snap/v1/transactions', false, $context);
        if ($response === false) {
            Logger::warning('billing', 'Midtrans Snap request failed', ['order_id' => $orderId]);
            return ['ok' => false, 'error' => I18n::t('Unable to reach the gateway.')];
        }
        $decoded = json_decode($response, true);
        if (!is_array($decoded) || empty($decoded['token'])) {
            $message = is_array($decoded) ? (string) ($decoded['error_messages'][0] ?? I18n::t('invalid gateway response')) : I18n::t('invalid gateway response');
            return ['ok' => false, 'error' => $message];
        }
        return [
            'ok' => true,
            'token' => (string) $decoded['token'],
            'redirect_url' => (string) ($decoded['redirect_url'] ?? ''),
            'raw' => $decoded,
        ];
    }

    /**
     * Verifikasi signature notifikasi Midtrans:
     * sha512(order_id + status_code + gross_amount + server_key)
     */
    public static function verifyMidtransSignature(array $payload): bool
    {
        $serverKey = self::serverKey();
        if ($serverKey === '') {
            return false;
        }
        $orderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $gross = (string) ($payload['gross_amount'] ?? '');
        $signature = (string) ($payload['signature_key'] ?? '');
        if ($orderId === '' || $statusCode === '' || $gross === '' || $signature === '') {
            return false;
        }
        $expected = hash('sha512', $orderId . $statusCode . $gross . $serverKey);
        return hash_equals($expected, $signature);
    }

    /**
     * Perkiraan prorata saat upgrade/downgrade paket.
     * @return array{days_remaining: int, days_in_cycle: int, credit: float, charge: float, due: float, currency: string}
     */
    public static function proration(float $currentPrice, float $newPrice, string $periodEnd, float $currentUsageRatio = 0.0): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        try {
            $end = new \DateTimeImmutable($periodEnd . ' UTC');
        } catch (\Throwable) {
            $end = $now->modify('+30 days');
        }
        $secondsLeft = max(0, $end->getTimestamp() - $now->getTimestamp());
        $daysRemaining = (int) ceil($secondsLeft / 86400);
        $daysInCycle = 30;
        $factor = $daysInCycle > 0 ? min(1.0, $daysRemaining / $daysInCycle) : 0.0;
        $credit = round($currentPrice * $factor, 2);
        $charge = round($newPrice * $factor, 2);
        $due = max(0.0, round($charge - $credit, 2));
        return [
            'days_remaining' => $daysRemaining,
            'days_in_cycle' => $daysInCycle,
            'credit' => $credit,
            'charge' => $charge,
            'due' => $due,
            'currency' => (string) (SettingsService::get('payment.currency') ?? 'IDR'),
        ];
    }
}
