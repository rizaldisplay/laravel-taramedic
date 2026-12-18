<?php

namespace App\Enums\Pengadaan;

use App\Support\HasOptions;

/** supplier_payments.status; label = teks pill di frontend (pembayaran). */
enum StatusPembayaran: string
{
    use HasOptions;

    case Draft = 'draft';
    case MenungguPersetujuan = 'menunggu_persetujuan';
    case Dialokasikan = 'dialokasikan';
    case Ditolak = 'ditolak';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::MenungguPersetujuan => 'Menunggu Persetujuan',
            self::Dialokasikan => 'Dialokasikan',
            self::Ditolak => 'Ditolak',
            self::Dibatalkan => 'Dibatalkan',
        };
    }
}
