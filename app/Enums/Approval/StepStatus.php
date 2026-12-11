<?php

namespace App\Enums\Approval;

/** Status satu tahap dalam rantai persetujuan pengajuan. */
enum StepStatus: string
{
    case Menunggu = 'menunggu';
    case Aktif = 'aktif';
    case Disetujui = 'disetujui';
    case Dikembalikan = 'dikembalikan';
    case Ditolak = 'ditolak';

    public function label(): string
    {
        return match ($this) {
            self::Menunggu => 'Belum Sampai',
            self::Aktif => 'Menunggu Keputusan',
            self::Disetujui => 'Disetujui',
            self::Dikembalikan => 'Dikembalikan',
            self::Ditolak => 'Ditolak',
        };
    }
}
