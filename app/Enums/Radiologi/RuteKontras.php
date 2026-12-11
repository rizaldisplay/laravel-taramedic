<?php

namespace App\Enums\Radiologi;

enum RuteKontras: string
{
    case Intravena = 'intravena';
    case Oral = 'oral';
    case Rektal = 'rektal';
    case Intraartikular = 'intraartikular';
    case Lainnya = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::Intravena => 'Intravena',
            self::Oral => 'Oral',
            self::Rektal => 'Rektal',
            self::Intraartikular => 'Intraartikular',
            self::Lainnya => 'Lainnya',
        };
    }
}
