<?php

namespace App\Enums\Farmasi;

use App\Support\HasOptions;

/** Status tarif di halaman Tarif Obat. Diarsipkan = nonaktif + `diarsipkan_at` (disembunyikan dari pemakaian). */
enum StatusTarifFarmasi: string
{
    use HasOptions;

    case Aktif = 'Aktif';
    case Nonaktif = 'Nonaktif';
    case Diarsipkan = 'Diarsipkan';
}
