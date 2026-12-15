<?php

namespace App\Support\Perangkat;

/**
 * Pengurai user agent sederhana (tanpa dependensi) untuk tampilan Manajemen Perangkat.
 * Hasil hanya perkiraan: jenis perangkat, sistem operasi, dan peramban.
 */
final class UserAgent
{
    /** @return array{jenis: 'desktop'|'ponsel'|'tablet', os: string, peramban: string, nama: string} */
    public static function parse(?string $ua): array
    {
        $ua = (string) $ua;
        $jenis = self::jenis($ua);
        $os = self::os($ua);
        $peramban = self::peramban($ua);

        $nama = match (true) {
            $os !== 'Tidak dikenal' && $peramban !== 'Tidak dikenal' => "{$peramban} di {$os}",
            $os !== 'Tidak dikenal' => $os,
            $peramban !== 'Tidak dikenal' => $peramban,
            default => 'Perangkat tidak dikenal',
        };

        return ['jenis' => $jenis, 'os' => $os, 'peramban' => $peramban, 'nama' => $nama];
    }

    private static function jenis(string $ua): string
    {
        if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $ua) || (stripos($ua, 'Android') !== false && stripos($ua, 'Mobile') === false)) {
            return 'tablet';
        }

        return preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $ua) ? 'ponsel' : 'desktop';
    }

    private static function os(string $ua): string
    {
        $versi = fn (string $v): string => str_replace('_', '.', $v);

        return match (true) {
            (bool) preg_match('/Windows NT 10\.0/', $ua) => 'Windows 10/11',
            (bool) preg_match('/Windows NT 6\.3/', $ua) => 'Windows 8.1',
            (bool) preg_match('/Windows NT 6\.1/', $ua) => 'Windows 7',
            str_contains($ua, 'Windows') => 'Windows',
            (bool) preg_match('/(?:iPhone|CPU) OS (\d+(?:_\d+)?)/', $ua, $m) => 'iOS '.$versi($m[1]),
            (bool) preg_match('/Android (\d+(?:\.\d+)?)/', $ua, $m) => 'Android '.$m[1],
            (bool) preg_match('/Mac OS X (\d+(?:[_.]\d+)?)/', $ua, $m) => 'macOS '.$versi($m[1]),
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Tidak dikenal',
        };
    }

    private static function peramban(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/Edg(?:e|A|iOS)?\/(\d+)/', $ua, $m) => 'Edge '.$m[1],
            (bool) preg_match('/OPR\/(\d+)/', $ua, $m) => 'Opera '.$m[1],
            (bool) preg_match('/SamsungBrowser\/(\d+)/', $ua, $m) => 'Samsung Internet '.$m[1],
            (bool) preg_match('/(?:Firefox|FxiOS)\/(\d+)/', $ua, $m) => 'Firefox '.$m[1],
            (bool) preg_match('/(?:Chrome|CriOS)\/(\d+)/', $ua, $m) => 'Chrome '.$m[1],
            (bool) preg_match('/Version\/(\d+).*Safari/', $ua, $m) => 'Safari '.$m[1],
            default => 'Tidak dikenal',
        };
    }
}
