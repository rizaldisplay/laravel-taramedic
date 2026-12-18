<?php

namespace App\Enums\Pengadaan;

use App\Support\HasOptions;

/** supplier_invoices.status; label = teks pill di frontend (faktur-pemasok). */
enum StatusFaktur: string
{
    use HasOptions;

    case Draft = 'draft';
    case BelumDibayar = 'belum_dibayar';
    case DibayarSebagian = 'dibayar_sebagian';
    case Lunas = 'lunas';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::BelumDibayar => 'Belum Dibayar',
            self::DibayarSebagian => 'Dibayar Sebagian',
            self::Lunas => 'Lunas',
            self::Dibatalkan => 'Dibatalkan',
        };
    }

    /** Faktur yang sudah diposting dan berlaku: memakai jatah tagihan baris GR. */
    public static function berlaku(): array
    {
        return [self::BelumDibayar->value, self::DibayarSebagian->value, self::Lunas->value];
    }

    /** Masih ada sisa tagihan yang bisa dibayar. */
    public function bisaDibayar(): bool
    {
        return in_array($this, [self::BelumDibayar, self::DibayarSebagian], true);
    }
}
