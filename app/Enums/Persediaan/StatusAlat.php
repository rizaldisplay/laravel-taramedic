<?php

namespace App\Enums\Persediaan;

use App\Support\HasOptions;

/** medical_assets.status; label = teks badge di frontend (Alat Reusable). */
enum StatusAlat: string
{
    use HasOptions;

    case Tersedia = 'tersedia';
    case Digunakan = 'digunakan';
    case Sterilisasi = 'sterilisasi';
    case Kalibrasi = 'kalibrasi';
    case Rusak = 'rusak';

    public function label(): string
    {
        return match ($this) {
            self::Tersedia => 'Tersedia',
            self::Digunakan => 'Digunakan',
            self::Sterilisasi => 'Sterilisasi',
            self::Kalibrasi => 'Kalibrasi / Servis',
            self::Rusak => 'Rusak / Nonaktif',
        };
    }
}
