<?php

namespace App\Enums\Pengadaan;

/** procurement_request_logs.aksi: judul baris Riwayat Permintaan. */
enum AksiPermintaan: string
{
    case Dibuat = 'dibuat';
    case Diubah = 'diubah';
    case Diajukan = 'diajukan';
    case Ditarik = 'ditarik';
    case Dikembalikan = 'dikembalikan';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';
    case JadiPo = 'jadi_po';
    case PoBatal = 'po_batal';

    public function label(): string
    {
        return match ($this) {
            self::Dibuat => 'Draf dibuat',
            self::Diubah => 'Draf diperbarui',
            self::Diajukan => 'Diajukan untuk tinjauan',
            self::Ditarik => 'Pengajuan ditarik',
            self::Dikembalikan => 'Dikembalikan untuk revisi',
            self::Disetujui => 'Permintaan disetujui',
            self::Ditolak => 'Permintaan ditolak',
            self::JadiPo => 'Dibuatkan Pesanan Pembelian',
            self::PoBatal => 'Pesanan Pembelian dibatalkan',
        };
    }
}
