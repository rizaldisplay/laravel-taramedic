<?php

namespace App\Enums\Pengadaan;

/** supplier_invoice_logs.aksi: judul baris riwayat faktur. */
enum AksiFaktur: string
{
    case Dibuat = 'dibuat';
    case Diubah = 'diubah';
    case Diposting = 'diposting';
    case Pembayaran = 'pembayaran';
    case Lunas = 'lunas';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Dibuat => 'Draft faktur dibuat',
            self::Diubah => 'Draft faktur diperbarui',
            self::Diposting => 'Faktur diposting sebagai utang',
            self::Pembayaran => 'Pembayaran dicatat',
            self::Lunas => 'Faktur lunas',
            self::Dibatalkan => 'Faktur dibatalkan',
        };
    }
}
