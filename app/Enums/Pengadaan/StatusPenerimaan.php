<?php

namespace App\Enums\Pengadaan;

use App\Support\HasOptions;

/** goods_receipts.status; label = teks pill di frontend (penerimaan). */
enum StatusPenerimaan: string
{
    use HasOptions;

    case Draft = 'draft';
    case Diposting = 'diposting';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Diposting => 'Diposting',
            self::Dibatalkan => 'Dibatalkan',
        };
    }
}
