<?php

namespace App\Enums\Pengadaan;

use App\Support\HasOptions;

/** Nilai disimpan di suppliers.jenis; label = teks yang tampil di frontend (pemasok-mapping). */
enum JenisPemasok: string
{
    use HasOptions;

    case Produsen = 'produsen';
    case Distributor = 'distributor';
    case Pbf = 'pbf';

    public function label(): string
    {
        return match ($this) {
            self::Produsen => 'Produsen yang menjual langsung',
            self::Distributor => 'Distributor',
            self::Pbf => 'Pedagang Besar Farmasi',
        };
    }
}
