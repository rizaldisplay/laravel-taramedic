<?php

namespace App\Enums\Farmasi;

use App\Support\HasOptions;

/** Kelas produk farmasi. Hanya `Obat` yang dipetakan ke FHIR Medication SATUSEHAT. */
enum KelasProduk: string
{
    use HasOptions;

    case Obat = 'Obat';
    case Bmhp = 'BMHP';
    case Alkes = 'Alkes';
}
