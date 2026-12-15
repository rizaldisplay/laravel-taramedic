<?php

namespace App\Support\PerangkatPublik;

use Illuminate\Support\Str;

/**
 * Kode pairing 8 karakter tanpa huruf/angka yang mirip (0/O, 1/I/L), ditampilkan "ABCD-2345".
 * Disimpan sebagai HMAC (kunci APP_KEY), jadi bocornya tabel tidak membuka kode aktif.
 */
final class KodePairing
{
    private const ALFABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function buat(): string
    {
        $kode = '';
        for ($i = 0; $i < 8; $i++) {
            $kode .= self::ALFABET[random_int(0, strlen(self::ALFABET) - 1)];
        }

        return substr($kode, 0, 4).'-'.substr($kode, 4);
    }

    public static function normalisasi(string $kode): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($kode)) ?? '';
    }

    public static function hash(string $kode): string
    {
        return hash_hmac('sha256', self::normalisasi($kode), (string) config('app.key'));
    }

    public static function token(): string
    {
        return Str::random(64);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
