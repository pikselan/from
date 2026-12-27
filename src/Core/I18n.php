<?php

declare(strict_types=1);

namespace From\Core {

/**
 * I18n — pelokalan antarmuka dua bahasa: English (default) dan Bahasa Indonesia.
 *
 * Sumber teks di view selalu Bahasa Inggris. `t('Save changes')` mengembalikan
 * terjemahan dari `lang/{locale}.php` bila ada; jika belum ada, teks Inggris
 * aslinya dipakai apa adanya. Jadi English selalu lengkap, sedangkan katalog
 * Indonesia dapat ditambah bertahap tanpa risiko halaman kosong.
 *
 * Pilihan bahasa disimpan pada sesi + cookie `from_lang` dan bisa dipaksa lewat
 * parameter `?lang=en|id` (tetap di halaman yang sama lewat I18n::switchUrl()).
 */
final class I18n
{
    public const SUPPORTED = ['en', 'id'];
    public const DEFAULT_LOCALE = 'en';
    public const COOKIE = 'from_lang';

    private static ?string $locale = null;

    /** @var array<string, string>|null */
    private static ?array $messages = null;

    /**
     * Menentukan locale aktif: ?lang= > sesi > cookie > Accept-Language > default.
     */
    public static function init(): void
    {
        $requested = isset($_GET['lang']) && is_string($_GET['lang']) ? strtolower(trim($_GET['lang'])) : '';
        if ($requested !== '' && in_array($requested, self::SUPPORTED, true)) {
            self::remember($requested);
            self::setLocale($requested);
            return;
        }

        $fromSession = isset($_SESSION['locale']) && is_string($_SESSION['locale']) ? $_SESSION['locale'] : '';
        if (in_array($fromSession, self::SUPPORTED, true)) {
            self::setLocale($fromSession);
            return;
        }

        $fromCookie = isset($_COOKIE[self::COOKIE]) && is_string($_COOKIE[self::COOKIE]) ? strtolower($_COOKIE[self::COOKIE]) : '';
        if (in_array($fromCookie, self::SUPPORTED, true)) {
            self::remember($fromCookie);
            self::setLocale($fromCookie);
            return;
        }

        // Bahasa Indonesia hanya dipilih otomatis bila browser secara eksplisit
        // meminta `id`; selain itu English dipakai sebagai default produk.
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        if ($accept !== '' && preg_match('/^\s*id(?:[-;,])/', $accept) === 1) {
            self::remember('id');
            self::setLocale('id');
            return;
        }

        self::setLocale(self::DEFAULT_LOCALE);
    }

    public static function setLocale(string $locale): void
    {
        self::$locale = in_array($locale, self::SUPPORTED, true) ? $locale : self::DEFAULT_LOCALE;
        self::$messages = null;
    }

    public static function locale(): string
    {
        if (self::$locale === null) {
            self::setLocale(self::DEFAULT_LOCALE);
        }
        return (string) self::$locale;
    }

    /** Atribut `lang` untuk elemen <html>. */
    public static function htmlLang(): string
    {
        return self::locale();
    }

    public static function is(string $locale): bool
    {
        return self::locale() === $locale;
    }

    /**
     * Terjemahkan teks Inggris ke locale aktif.
     *
     * @param array<string, string|int|float> $params placeholder :nama
     */
    public static function t(string $text, array $params = []): string
    {
        $messages = self::messages();
        $translated = $messages[$text] ?? $text;
        if ($params === []) {
            return $translated;
        }
        $replace = [];
        foreach ($params as $key => $value) {
            $replace[':' . $key] = (string) $value;
        }
        return strtr($translated, $replace);
    }

    /** Nama bahasa untuk ditampilkan di pemilih bahasa. */
    public static function label(string $locale): string
    {
        return $locale === 'id' ? 'Indonesia' : 'English';
    }

    public static function shortLabel(string $locale): string
    {
        return strtoupper($locale);
    }

    /**
     * URL halaman saat ini dengan locale tertentu (query lain dipertahankan).
     */
    public static function switchUrl(string $locale): string
    {
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $query = [];
        $rawQuery = (string) ($_SERVER['QUERY_STRING'] ?? '');
        if ($rawQuery !== '') {
            parse_str($rawQuery, $query);
        }
        // Router rewrite menambahkan route/section sebagai query internal; jangan
        // dibocorkan ke URL publik — susun kembali path aslinya.
        if (isset($query['route'])) {
            $route = (string) $query['route'];
            $section = (string) ($query['section'] ?? '');
            unset($query['route'], $query['section']);
            $path = '/' . ltrim($route, '/');
            if ($section !== '') {
                $path .= '/' . ltrim($section, '/');
            }
        }
        unset($query['lang']);
        $query['lang'] = in_array($locale, self::SUPPORTED, true) ? $locale : self::DEFAULT_LOCALE;
        return $path . '?' . http_build_query($query);
    }

    /** @return array<string, string> */
    private static function messages(): array
    {
        if (self::$messages !== null) {
            return self::$messages;
        }
        $locale = self::locale();
        $file = dirname(__DIR__, 2) . '/lang/' . $locale . '.php';
        $loaded = [];
        if (is_file($file)) {
            $data = require $file;
            if (is_array($data)) {
                foreach ($data as $key => $value) {
                    if (is_string($key) && is_string($value)) {
                        $loaded[$key] = $value;
                    }
                }
            }
        }
        self::$messages = $loaded;
        return self::$messages;
    }

    private static function remember(string $locale): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['locale'] = $locale;
        }
        if (!headers_sent()) {
            setcookie(self::COOKIE, $locale, [
                'expires' => time() + 31536000,
                'path' => '/',
                'samesite' => 'Lax',
                'httponly' => false,
            ]);
        }
    }
}

}

namespace {
    if (!function_exists('t')) {
        /**
         * Shorthand global: t('Save changes') / t('Hi :name', ['name' => $name]).
         *
         * Didefinisikan di namespace global agar view (di-include dari router
         * tanpa namespace) bisa memanggil `t()` langsung.
         *
         * @param array<string, string|int|float> $params
         */
        function t(string $text, array $params = []): string
        {
            return \From\Core\I18n::t($text, $params);
        }
    }
}
