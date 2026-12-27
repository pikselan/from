<?php

declare(strict_types=1);

namespace From\Core;

use From\Services\SettingsService;

/**
 * Brand — sumber tunggal identitas produk "From — Web Analytics & Monitoring".
 *
 * Semua judul halaman, tagline, deskripsi meta, nama modul, dan microcopy
 * diambil dari sini agar konsisten di landing, auth, dashboard, laporan,
 * email, dan konsol admin.
 */
final class Brand
{
    public const SHORT = 'From';
    public const NAME = 'From — Web Analytics & Monitoring';
    public const TAGLINE = 'From raw data to clear reports.';
    public const PHILOSOPHY = 'From A to B';
    public const META_TITLE = 'From — Web Analytics & Monitoring';
    public const META_DESCRIPTION = 'From — Web Analytics & Monitoring. Privacy-first multi-tenant web analytics, SEO diagnostic lite, security header & TLS hygiene, uptime/latency monitoring, and automated reporting. From raw data to clear reports.';

    /** Modul inti + tagline resmi. */
    public const MODULES = [
        'analytics' => [
            'label' => 'Privacy-First Web Analytics',
            'short' => 'Web Analytics',
            'tagline' => 'From visits to clear insights',
            'description' => 'Snippet ringan, normalisasi URL, self-exclusion, hash IP harian bergaram, serta pemisahan raw event dan roll-up harian.',
        ],
        'seo' => [
            'label' => 'SEO Diagnostic Lite',
            'short' => 'SEO Diagnostic Lite',
            'tagline' => 'From hidden errors to search-ready pages',
            'description' => 'Memeriksa meta tag, canonical, robots.txt, dan kesiapan sitemap.xml beserta prioritas perbaikan.',
        ],
        'security' => [
            'label' => 'Security Header & TLS Hygiene',
            'short' => 'Security & TLS',
            'tagline' => 'From blind spots to stronger protection',
            'description' => 'Audit header keamanan HTTP dan postur sertifikat TLS/SSL dengan proteksi SSRF pada probe keluar.',
        ],
        'uptime' => [
            'label' => 'Uptime & Latency Monitoring',
            'short' => 'Uptime & Latency',
            'tagline' => 'From silent downtime to instant awareness',
            'description' => 'Pemeriksaan ketersediaan dan waktu respons terjadwal lewat satu cron runner ber-flock (cron/run.php).',
        ],
        'reports' => [
            'label' => 'Automated Reporting',
            'short' => 'Automated Reporting',
            'tagline' => 'From daily logs to ready-to-share reports',
            'description' => 'Ringkasan rapi lintas traffic, SEO, keamanan, dan uptime dalam UI terang/gelap.',
        ],
    ];

    /** Microcopy resmi. */
    public const MICROCOPY = [
        'empty' => 'From zero to insight — add your first domain to start monitoring.',
        'healthy' => 'Everything looks healthy. From checks to peace of mind.',
        'export' => 'From daily logs to ready-to-share reports.',
    ];

    public static function short(): string
    {
        $custom = SettingsService::appName();
        return $custom !== '' ? $custom : self::SHORT;
    }

    /** Nama merek penuh (memakai nama kustom admin bila diisi berbeda). */
    public static function name(): string
    {
        $short = self::short();
        return $short === self::SHORT ? self::NAME : $short . ' — Web Analytics & Monitoring';
    }

    public static function tagline(): string
    {
        $custom = trim((string) (SettingsService::get('branding.tagline') ?? ''));
        return $custom !== '' ? $custom : self::TAGLINE;
    }

    public static function metaDescription(): string
    {
        $custom = trim((string) (SettingsService::get('branding.meta_description') ?? ''));
        return $custom !== '' ? $custom : self::META_DESCRIPTION;
    }

    /** Judul tab: "Masuk · From — Web Analytics & Monitoring". */
    public static function title(?string $page = null): string
    {
        $page = trim((string) $page);
        return $page === '' ? self::name() : $page . ' · ' . self::name();
    }

    /** @return array{label: string, short: string, tagline: string, description: string} */
    public static function module(string $key): array
    {
        return self::MODULES[$key] ?? [
            'label' => ucfirst($key),
            'short' => ucfirst($key),
            'tagline' => self::TAGLINE,
            'description' => '',
        ];
    }
}
