<?php

namespace App\Enums\Pengadaan;

/** supplier_return_logs.aksi: judul baris riwayat retur. */
enum AksiRetur: string
{
    case Dibuat = 'dibuat';
    case Diubah = 'diubah';
    case Diajukan = 'diajukan';
    case Ditarik = 'ditarik';
    case Dikembalikan = 'dikembalikan';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';

    public function label(): string
    {
        return match ($this) {
            self::Dibuat => 'Draft retur dibuat',
            self::Diubah => 'Draft retur diperbarui',
            self::Diajukan => 'Diajukan untuk persetujuan',
            self::Ditarik => 'Pengajuan ditarik',
            self::Dikembalikan => 'Dikembalikan untuk revisi',
            self::Disetujui => 'Retur disetujui, stok dikurangi',
            self::Ditolak => 'Retur ditolak',
        };
    }
}
