<?php

namespace App\Enums\Approval;

/**
 * Status pengajuan: menunggu → disetujui | ditolak; dikembalikan (revisi oleh
 * pengaju lalu diajukan ulang); dibatalkan (ditarik pengaju).
 */
enum ApprovalStatus: string
{
    case Menunggu = 'menunggu';
    case Dikembalikan = 'dikembalikan';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Menunggu => 'Menunggu Tinjauan',
            self::Dikembalikan => 'Perlu Revisi',
            self::Disetujui => 'Disetujui',
            self::Ditolak => 'Ditolak',
            self::Dibatalkan => 'Dibatalkan',
        };
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Disetujui, self::Ditolak, self::Dibatalkan], true);
    }
}
