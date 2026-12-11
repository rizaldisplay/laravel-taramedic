<?php

namespace App\Enums\Approval;

/** Keputusan penyetuju pada tahap yang sedang aktif. */
enum Keputusan: string
{
    case Setuju = 'setuju';
    case Kembalikan = 'kembalikan';
    case Tolak = 'tolak';

    public function label(): string
    {
        return match ($this) {
            self::Setuju => 'Setuju',
            self::Kembalikan => 'Kembalikan',
            self::Tolak => 'Tolak',
        };
    }

    public function stepStatus(): StepStatus
    {
        return match ($this) {
            self::Setuju => StepStatus::Disetujui,
            self::Kembalikan => StepStatus::Dikembalikan,
            self::Tolak => StepStatus::Ditolak,
        };
    }

    public function logAksi(): LogAksi
    {
        return match ($this) {
            self::Setuju => LogAksi::Disetujui,
            self::Kembalikan => LogAksi::Dikembalikan,
            self::Tolak => LogAksi::Ditolak,
        };
    }

    /** Tolak dan kembalikan wajib disertai alasan. */
    public function wajibCatatan(): bool
    {
        return $this !== self::Setuju;
    }
}
