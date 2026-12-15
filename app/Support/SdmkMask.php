<?php

namespace App\Support;

final class SdmkMask
{
    /** "Budi Santoso" -> "B*** S******" : cukup untuk konfirmasi petugas tanpa membocorkan nama lengkap. */
    public static function name(string $name): string
    {
        return collect(preg_split('/\s+/', trim($name)))->filter()
            ->map(fn ($w) => mb_substr($w, 0, 1).str_repeat('*', max(0, mb_strlen($w) - 1)))
            ->implode(' ');
    }

    /** "3201234567890001" -> "3201********0001". Kosong bila NIK tidak ada. */
    public static function nik(string $nik): string
    {
        $len = mb_strlen($nik);

        return $len <= 8 ? str_repeat('*', $len) : mb_substr($nik, 0, 4).str_repeat('*', $len - 8).mb_substr($nik, -4);
    }
}
