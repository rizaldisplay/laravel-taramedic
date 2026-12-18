<?php

namespace App\Enums\Persediaan;

use App\Support\HasOptions;

/** stock_reservations.status; label = teks pill di frontend (saldo-batch). */
enum StatusReservasi: string
{
    use HasOptions;

    case Aktif = 'aktif';
    case Dilepas = 'dilepas';

    public function label(): string
    {
        return match ($this) {
            self::Aktif => 'Aktif',
            self::Dilepas => 'Dilepas',
        };
    }
}
