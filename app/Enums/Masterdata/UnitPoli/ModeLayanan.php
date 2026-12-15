<?php

namespace App\Enums\Masterdata\UnitPoli;

/** Cara pasien datang ke unit. Walk-in menolak jadwal kunjungan (appointment) baru untuk unit itu. */
enum ModeLayanan: string
{
    case WalkIn = 'walk_in';
    case Terjadwal = 'terjadwal';
    case Hybrid = 'hybrid';

    public function label(): string
    {
        return match ($this) {
            self::WalkIn => 'Walk-in',
            self::Terjadwal => 'Terjadwal',
            self::Hybrid => 'Walk-in & terjadwal',
        };
    }

    public function keterangan(): string
    {
        return match ($this) {
            self::WalkIn => 'Pasien datang langsung dan mengambil antrean. Jadwal kunjungan tidak bisa dibuat.',
            self::Terjadwal => 'Pasien diutamakan lewat jadwal kunjungan. Pendaftaran langsung tetap bisa untuk kasus mendesak.',
            self::Hybrid => 'Menerima pasien yang datang langsung maupun yang sudah punya jadwal.',
        };
    }

    public function menerimaJadwal(): bool
    {
        return $this !== self::WalkIn;
    }
}
