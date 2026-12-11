<?php

namespace App\Enums\Laboratorium;

/** Bentuk nilai hasil = tipe Observation.value[x] di SATUSEHAT. */
enum JenisHasilLab: string
{
    case Numerik = 'numerik';
    case Teks = 'teks';
    case Kualitatif = 'kualitatif';

    public function label(): string
    {
        return match ($this) {
            self::Numerik => 'Numerik · Kuantitatif',
            self::Teks => 'Teks · Deskriptif',
            self::Kualitatif => 'Kualitatif · Reaktif/Non-reaktif',
        };
    }

    /** Observation.value[x] yang dipakai. */
    public function fhirValue(): string
    {
        return match ($this) {
            self::Numerik => 'valueQuantity',
            self::Teks => 'valueString',
            self::Kualitatif => 'valueCodeableConcept',
        };
    }

    /** Dari nilai enum, label, atau kata pertama label (impor CSV). */
    public static function dariTeks(?string $teks): ?self
    {
        $t = mb_strtolower(trim((string) $teks));
        foreach (self::cases() as $c) {
            if ($t === $c->value || $t === mb_strtolower($c->label()) || str_starts_with($t, $c->value)) {
                return $c;
            }
        }

        return null;
    }
}
