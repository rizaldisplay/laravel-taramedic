<?php

namespace App\Enums\Laboratorium;

enum StatusPemetaanLoinc: string
{
    case PerluDitinjau = 'perlu_ditinjau';
    case TerpetakanLokal = 'terpetakan_lokal';

    public function label(): string
    {
        return match ($this) {
            self::PerluDitinjau => 'Perlu ditinjau',
            self::TerpetakanLokal => 'Terpetakan lokal',
        };
    }
}
