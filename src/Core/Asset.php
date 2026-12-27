<?php

declare(strict_types=1);

namespace From\Core;

/**
 * Asset — versi otomatis untuk berkas statis (CSS/JS).
 *
 * Menambahkan `?v=<mtime>` agar peramban mengambil ulang aset setelah build
 * Tailwind atau perubahan JS, tanpa perlu menaikkan nama berkas.
 */
final class Asset
{
    public static function url(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        $file = dirname(__DIR__, 2) . '/public' . $path;
        $version = is_file($file) ? (string) filemtime($file) : '';

        return $version !== '' ? $path . '?v=' . $version : $path;
    }
}
