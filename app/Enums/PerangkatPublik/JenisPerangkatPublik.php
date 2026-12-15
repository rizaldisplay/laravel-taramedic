<?php

namespace App\Enums\PerangkatPublik;

enum JenisPerangkatPublik: string
{
    case Kiosk = 'kiosk';
    case Display = 'display';

    public function label(): string
    {
        return match ($this) {
            self::Kiosk => 'Mesin Antrean',
            self::Display => 'Layar Antrean',
        };
    }
}
