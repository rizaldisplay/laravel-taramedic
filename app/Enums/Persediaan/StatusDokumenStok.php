<?php

namespace App\Enums\Persediaan;

use App\Support\HasOptions;

/** stock_documents.status; label = teks pill di frontend. */
enum StatusDokumenStok: string
{
    use HasOptions;

    case Draft = 'draft';
    case MenungguPersetujuan = 'menunggu_persetujuan';
    case Diposting = 'diposting';
    case Ditolak = 'ditolak';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::MenungguPersetujuan => 'Menunggu Persetujuan',
            self::Diposting => 'Diposting',
            self::Ditolak => 'Ditolak',
        };
    }
}
