<?php
declare(strict_types=1);

namespace From;

/** Parser UA ringan tanpa dependensi (device, OS, browser). */
final class UserAgent
{
    public static function parse(string $ua): array
    {
        $ua = substr($ua, 0, 512);
        $device = 'desktop';
        if (preg_match('/iPad|Tablet|PlayBook|Silk|Android(?!.*Mobile)/i', $ua)) {
            $device = 'tablet';
        } elseif (preg_match('/Mobile|iPhone|iPod|Android|Windows Phone|BlackBerry|Opera Mini/i', $ua)) {
            $device = 'mobile';
        }

        $os = 'Unknown';
        if (preg_match('/Windows NT 10\.0/i', $ua))            $os = 'Windows 10/11';
        elseif (preg_match('/Windows NT 6\.3/i', $ua))         $os = 'Windows 8.1';
        elseif (preg_match('/Windows NT 6\.2/i', $ua))         $os = 'Windows 8';
        elseif (preg_match('/Windows NT/i', $ua))              $os = 'Windows';
        elseif (preg_match('/iPhone|iPad|iPod/i', $ua))        $os = 'iOS';
        elseif (preg_match('/Mac OS X (\d+[._]\d+)/i', $ua, $m)) $os = 'macOS ' . str_replace('_', '.', $m[1]);
        elseif (preg_match('/Macintosh|Mac OS/i', $ua))        $os = 'macOS';
        elseif (preg_match('/Android (\d+(\.\d+)?)/i', $ua, $m)) $os = 'Android ' . $m[1];
        elseif (preg_match('/Linux/i', $ua))                   $os = 'Linux';
        elseif (preg_match('/CrOS/i', $ua))                    $os = 'ChromeOS';

        $browser = 'Unknown';
        if (preg_match('/Edg\/([\d.]+)/i', $ua, $m))           $browser = 'Edge ' . (int) $m[1];
        elseif (preg_match('/OPR\/([\d.]+)/i', $ua, $m))       $browser = 'Opera ' . (int) $m[1];
        elseif (preg_match('/Firefox\/([\d.]+)/i', $ua, $m))   $browser = 'Firefox ' . (int) $m[1];
        elseif (preg_match('/Chrome\/([\d.]+)/i', $ua, $m))    $browser = 'Chrome ' . (int) $m[1];
        elseif (preg_match('/Version\/([\d.]+).*Safari/i', $ua, $m)) $browser = 'Safari ' . (int) $m[1];
        elseif (preg_match('/MSIE ([\d.]+)|Trident.*rv:([\d.]+)/i', $ua, $m)) $browser = 'IE ' . (int) ($m[1] ?: $m[2]);
        elseif (preg_match('/SamsungBrowser\/([\d.]+)/i', $ua, $m)) $browser = 'Samsung Internet ' . (int) $m[1];

        return [
            'device_type' => $device,
            'os'          => substr($os, 0, 60),
            'browser'     => substr($browser, 0, 60),
        ];
    }
}
