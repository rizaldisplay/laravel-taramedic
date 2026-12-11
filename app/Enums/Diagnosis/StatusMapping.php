<?php

namespace App\Enums\Diagnosis;

/** Validasi lokal: kode & display sudah dicocokkan petugas dengan referensi ICD-10 WHO. Bukan bukti sinkron SATUSEHAT. */
enum StatusMapping: string
{
    case BelumDipetakan = 'belum_dipetakan';
    case TervalidasiLokal = 'tervalidasi_lokal';

    public function label(): string
    {
        return match ($this) {
            self::BelumDipetakan => 'Belum dipetakan',
            self::TervalidasiLokal => 'Tervalidasi lokal',
        };
    }
}
