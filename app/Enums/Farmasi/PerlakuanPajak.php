<?php

namespace App\Enums\Farmasi;

use App\Support\HasOptions;

enum PerlakuanPajak: string
{
    use HasOptions;

    case DiLuarPendapatan = 'Pajak di Luar Pendapatan';
    case TermasukHarga = 'Pajak Termasuk di Harga';
}
