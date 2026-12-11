<?php

namespace App\Enums\Farmasi;

use App\Support\HasOptions;

/**
 * Jenis produk obat. `medicationType()` = extension `medicationType` SATUSEHAT
 * (http://terminology.kemkes.go.id/CodeSystem/medication-type): NC non-racikan, SD racikan.
 */
enum JenisProdukObat: string
{
    use HasOptions;

    case Generik = 'Generik';
    case Merek = 'Merek';
    case Racikan = 'Racikan';

    public const SISTEM = 'http://terminology.kemkes.go.id/CodeSystem/medication-type';

    /** @return array{code: string, display: string} */
    public function medicationType(): array
    {
        return $this === self::Racikan
            ? ['code' => 'SD', 'display' => 'Gives of such doses']
            : ['code' => 'NC', 'display' => 'Non-compound'];
    }
}
