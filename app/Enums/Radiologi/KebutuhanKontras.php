<?php

namespace App\Enums\Radiologi;

enum KebutuhanKontras: string
{
    case Tanpa = 'tanpa';
    case Dengan = 'dengan';
    case Opsional = 'opsional';

    public function label(): string
    {
        return match ($this) {
            self::Tanpa => 'Tanpa kontras',
            self::Dengan => 'Dengan kontras',
            self::Opsional => 'Kontras opsional',
        };
    }
}
