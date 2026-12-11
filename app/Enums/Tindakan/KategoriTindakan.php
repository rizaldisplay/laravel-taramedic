<?php

namespace App\Enums\Tindakan;

/** Kategori tindakan -> Procedure.category (SNOMED CT) SATUSEHAT. */
enum KategoriTindakan: string
{
    case Konsultasi = 'konsultasi';
    case Edukasi = 'edukasi';
    case Pemeriksaan = 'pemeriksaan';
    case TindakanMedis = 'tindakan_medis';
    case TindakanBedah = 'tindakan_bedah';

    public function label(): string
    {
        return match ($this) {
            self::Konsultasi => 'Konsultasi',
            self::Edukasi => 'Edukasi',
            self::Pemeriksaan => 'Pemeriksaan',
            self::TindakanMedis => 'Tindakan Medis',
            self::TindakanBedah => 'Tindakan Bedah',
        };
    }

    /** @return array{0: string, 1: string} [kode SNOMED CT, display] */
    public function snomed(): array
    {
        return match ($this) {
            self::Konsultasi => ['11429006', 'Consultation'],
            self::Edukasi => ['409073007', 'Education'],
            self::Pemeriksaan => ['103693007', 'Diagnostic procedure'],
            self::TindakanMedis => ['277132007', 'Therapeutic procedure'],
            self::TindakanBedah => ['387713003', 'Surgical procedure'],
        };
    }

    /** Terima value atau label (untuk impor CSV). */
    public static function dariTeks(?string $teks): ?self
    {
        $t = mb_strtolower(trim((string) $teks));
        foreach (self::cases() as $c) {
            if ($t === $c->value || $t === mb_strtolower($c->label())) {
                return $c;
            }
        }

        return null;
    }
}
