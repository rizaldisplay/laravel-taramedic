<?php

namespace App\Enums\Pengadaan;

/** supplier_payment_logs.aksi: judul baris riwayat pembayaran. */
enum AksiPembayaran: string
{
    case Dibuat = 'dibuat';
    case Diubah = 'diubah';
    case Diajukan = 'diajukan';
    case Ditarik = 'ditarik';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Dibuat => 'Draft pembayaran dibuat',
            self::Diubah => 'Draft pembayaran diperbarui',
            self::Diajukan => 'Diajukan untuk persetujuan',
            self::Ditarik => 'Pengajuan ditarik',
            self::Disetujui => 'Disetujui, dialokasikan ke faktur',
            self::Ditolak => 'Pembayaran ditolak',
            self::Dibatalkan => 'Draft pembayaran dibatalkan',
        };
    }
}
