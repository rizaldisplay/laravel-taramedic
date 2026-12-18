<?php

namespace App\Enums\Persediaan;

/** Kelayakan lot (dihitung, tidak disimpan). Urutan prioritas: diblokir > kedaluwarsa > layak. */
enum KelayakanLot: string
{
    case Layak = 'layak';
    case Kedaluwarsa = 'kedaluwarsa';
    case Diblokir = 'diblokir';

    public function label(): string
    {
        return match ($this) {
            self::Layak => 'Layak',
            self::Kedaluwarsa => 'Kedaluwarsa',
            self::Diblokir => 'Diblokir',
        };
    }
}
