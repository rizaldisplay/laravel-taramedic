<?php

namespace App\Enums\Farmasi;

use App\Support\HasOptions;

enum JenisPajak: string
{
    use HasOptions;

    case None = 'none';
    case Ppn = 'ppn';
    case Pph = 'pph';
}
