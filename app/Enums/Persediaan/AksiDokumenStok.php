<?php

namespace App\Enums\Persediaan;

/** stock_document_logs.aksi */
enum AksiDokumenStok: string
{
    case Dibuat = 'dibuat';
    case Diubah = 'diubah';
    case Diposting = 'diposting';
    case Diajukan = 'diajukan';
    case Ditarik = 'ditarik';
    case Dikembalikan = 'dikembalikan';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';

    public function label(): string
    {
        return match ($this) {
            self::Dibuat => 'Dibuat',
            self::Diubah => 'Diubah',
            self::Diposting => 'Diposting',
            self::Diajukan => 'Diajukan',
            self::Ditarik => 'Pengajuan ditarik',
            self::Dikembalikan => 'Dikembalikan',
            self::Disetujui => 'Disetujui & diposting',
            self::Ditolak => 'Ditolak',
        };
    }
}
