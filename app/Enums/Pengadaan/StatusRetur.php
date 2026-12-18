<?php

namespace App\Enums\Pengadaan;

use App\Support\HasOptions;

/** supplier_returns.status; label = teks pill di frontend (retur-pemasok). */
enum StatusRetur: string
{
    use HasOptions;

    case Draft = 'draft';
    case MenungguPersetujuan = 'menunggu_persetujuan';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::MenungguPersetujuan => 'Menunggu Persetujuan',
            self::Disetujui => 'Disetujui',
            self::Ditolak => 'Ditolak',
        };
    }

    /** Retur yang memakai jatah stok/penerimaan: sedang diajukan (stok dicadangkan) atau sudah disetujui. */
    public static function memakaiJatah(): array
    {
        return [self::MenungguPersetujuan->value, self::Disetujui->value];
    }
}
