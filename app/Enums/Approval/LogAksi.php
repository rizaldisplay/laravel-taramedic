<?php

namespace App\Enums\Approval;

/** Jejak aktivitas pengajuan (ditampilkan sebagai linimasa). */
enum LogAksi: string
{
    case Diajukan = 'diajukan';
    case DiajukanUlang = 'diajukan_ulang';
    case Disetujui = 'disetujui';
    case Dikembalikan = 'dikembalikan';
    case Ditolak = 'ditolak';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Diajukan => 'Diajukan',
            self::DiajukanUlang => 'Diajukan ulang',
            self::Disetujui => 'Disetujui',
            self::Dikembalikan => 'Dikembalikan untuk revisi',
            self::Ditolak => 'Ditolak',
            self::Dibatalkan => 'Pengajuan ditarik',
        };
    }

    /** @return list<string> Aksi yang merupakan keputusan penyetuju (untuk tab Riwayat). */
    public static function keputusan(): array
    {
        return [self::Disetujui->value, self::Dikembalikan->value, self::Ditolak->value];
    }
}
