<?php

declare(strict_types=1);

namespace From\Core;

/**
 * Authenticated encryption (AES-256-GCM) for sensitive secrets such as webhook URLs/tokens.
 */
final class Crypto
{
    private static function keyBytes(): string
    {
        $raw = (string) Config::get('app.encryption_key', '');
        if ($raw === '') {
            throw new \RuntimeException('APP_ENCRYPTION_KEY is not configured.');
        }
        if (strlen($raw) === 64 && ctype_xdigit($raw)) {
            $bin = hex2bin($raw);
            if ($bin !== false && strlen($bin) === 32) {
                return $bin;
            }
        }
        return hash('sha256', $raw, true);
    }

    /**
     * Encrypt plaintext into versioned AES-256-GCM token: v1:<base64(iv|tag|ciphertext)>
     */
    public static function encrypt(?string $plaintext): ?string
    {
        if ($plaintext === null || $plaintext === '') {
            return null;
        }
        $key = self::keyBytes();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'from-aad-v1');
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypt versioned AES-256-GCM token. Returns null if empty or tampered.
     */
    public static function decrypt(?string $encoded): ?string
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }
        if (!str_starts_with($encoded, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($encoded, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $key = self::keyBytes();
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'from-aad-v1');
        return $plaintext === false ? null : $plaintext;
    }

    /**
     * Mask sensitive URL or token for UI display (never leaks raw secret).
     */
    public static function maskSecret(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $len = mb_strlen($value);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return mb_substr($value, 0, 4) . str_repeat('*', max(4, $len - 8)) . mb_substr($value, -4);
    }
}
