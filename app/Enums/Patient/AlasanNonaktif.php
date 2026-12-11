<?php

namespace App\Enums\Patient;

/** Alasan pasien dinonaktifkan dari master (data tetap disimpan). */
enum AlasanNonaktif: string
{
    case Duplikat = 'duplikat';
    case Meninggal = 'meninggal';
    case Lainnya = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::Duplikat => 'Data ganda (duplikat)',
            self::Meninggal => 'Meninggal dunia',
            self::Lainnya => 'Lainnya',
        };
    }
}
