<?php

namespace App\Enums\Tindakan;

/** Validasi lokal mapping ICD-9-CM/SNOMED CT; bukan bukti sinkron SATUSEHAT. */
enum StatusMappingTindakan: string
{
    case PerluReview = 'perlu_review';
    case TervalidasiLokal = 'tervalidasi_lokal';
    case BelumDipetakan = 'belum_dipetakan';

    public function label(): string
    {
        return match ($this) {
            self::PerluReview => 'Perlu review',
            self::TervalidasiLokal => 'Tervalidasi lokal',
            self::BelumDipetakan => 'Belum dipetakan',
        };
    }
}
