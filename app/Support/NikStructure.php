<?php

namespace App\Support;

use App\Enums\Patient\JenisKelamin;
use Carbon\CarbonInterface;

/**
 * Struktur NIK Dukcapil (16 digit): 6 digit kode wilayah, 6 digit tanggal lahir
 * DDMMYY (perempuan: DD + 40), 4 digit nomor urut. SATUSEHAT mencocokkan pasien
 * ke data Dukcapil lewat NIK, jadi NIK yang strukturnya rusak pasti gagal.
 */
final class NikStructure
{
    public static function isValid(?string $nik): bool
    {
        if ($nik === null || ! preg_match('/^\d{16}$/', $nik)) {
            return false;
        }
        $prov = (int) substr($nik, 0, 2);
        $day = (int) substr($nik, 6, 2);
        $day = $day > 40 ? $day - 40 : $day;
        $month = (int) substr($nik, 8, 2);

        return $prov >= 11 && $prov <= 99
            && $day >= 1 && $day <= 31
            && $month >= 1 && $month <= 12
            && substr($nik, 12, 4) !== '0000';
    }

    /** NIK valid tapi tanggal/bulan/tahun lahir atau jenis kelamin di dalamnya tidak sama dengan data pasien. */
    public static function mismatch(string $nik, ?CarbonInterface $lahir, ?JenisKelamin $jk): bool
    {
        if (! self::isValid($nik) || $lahir === null) {
            return false;
        }
        $day = (int) substr($nik, 6, 2);
        $female = $day > 40;
        $day = $female ? $day - 40 : $day;

        return $day !== (int) $lahir->format('j')
            || (int) substr($nik, 8, 2) !== (int) $lahir->format('n')
            || substr($nik, 10, 2) !== $lahir->format('y')
            || ($jk !== null && $female !== ($jk === JenisKelamin::Perempuan));
    }
}
