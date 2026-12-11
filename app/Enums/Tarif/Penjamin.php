<?php

namespace App\Enums\Tarif;

/** Penjamin untuk tarif internal klinik (bukan tarif resmi/klaim penjamin). */
enum Penjamin: string
{
    case Umum = 'umum';
    case Bpjs = 'bpjs';
    case Asuransi = 'asuransi';

    public function label(): string
    {
        return match ($this) {
            self::Umum => 'Umum',
            self::Bpjs => 'BPJS',
            self::Asuransi => 'Asuransi',
        };
    }
}
