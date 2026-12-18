<?php

namespace App\Enums\Pengadaan;

/** purchase_order_logs.aksi: judul baris Riwayat Dokumen PO. */
enum AksiPesanan: string
{
    case Dibuat = 'dibuat';
    case Diubah = 'diubah';
    case Diajukan = 'diajukan';
    case Ditarik = 'ditarik';
    case Dikembalikan = 'dikembalikan';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';
    case Ditutup = 'ditutup';
    case Diterima = 'diterima';     // catatan = nomor penerimaan (GR)

    public function label(): string
    {
        return match ($this) {
            self::Dibuat => 'Draf PO dibuat',
            self::Diubah => 'Draf PO diperbarui',
            self::Diajukan => 'Diajukan untuk persetujuan',
            self::Ditarik => 'Pengajuan ditarik',
            self::Dikembalikan => 'Dikembalikan untuk revisi',
            self::Disetujui => 'PO disetujui',
            self::Ditolak => 'PO ditolak',
            self::Ditutup => 'PO ditutup',
            self::Diterima => 'Barang diterima',
        };
    }
}
