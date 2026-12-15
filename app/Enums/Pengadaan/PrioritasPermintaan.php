<?php

namespace App\Enums\Pengadaan;

use App\Support\HasOptions;

enum PrioritasPermintaan: string
{
    use HasOptions;

    case Normal = 'normal';
    case Tinggi = 'tinggi';
    case Urgent = 'urgent';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::Tinggi => 'Tinggi',
            self::Urgent => 'Urgent',
        };
    }
}
