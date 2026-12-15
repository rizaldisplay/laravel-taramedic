<?php

namespace App\Enums\InformasiKlinik;

enum KecepatanTeksBerjalan: string
{
    case Lambat = 'lambat';
    case Normal = 'normal';
    case Cepat = 'cepat';

    public function label(): string
    {
        return match ($this) {
            self::Lambat => 'Lambat',
            self::Normal => 'Normal',
            self::Cepat => 'Cepat',
        };
    }
}
