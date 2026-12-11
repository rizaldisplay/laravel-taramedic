<?php

namespace App\Enums\Klinis;

/** Kelompok referensi klinis beserta terminologi standar yang dipakai SATUSEHAT. */
enum KelompokReferensiKlinis: string
{
    case Kesadaran = 'kesadaran';
    case ObservasiVital = 'observasi_vital';
    case Nyeri = 'nyeri';
    case ZonaAnatomi = 'zona_anatomi';
    case RuteObat = 'rute_obat';
    case Triase = 'triase';

    public const SNOMED = 'http://snomed.info/sct';

    public const LOINC = 'http://loinc.org';

    public const ATC = 'http://www.whocc.no/atc';

    public const UCUM = 'http://unitsofmeasure.org';

    public function label(): string
    {
        return match ($this) {
            self::Kesadaran => 'Status kesadaran klinis',
            self::ObservasiVital => 'Kode observasi vital',
            self::Nyeri => 'Instrumen pengkajian nyeri',
            self::ZonaAnatomi => 'Zona anatomi',
            self::RuteObat => 'Rute pemberian obat',
            self::Triase => 'Kategori triase',
        };
    }

    /** System kode standar; null = acuan lokal (tidak ada kode nasional). */
    public function sistemKode(): ?string
    {
        return match ($this) {
            self::Kesadaran, self::ZonaAnatomi => self::SNOMED,
            self::ObservasiVital, self::Nyeri => self::LOINC,
            self::RuteObat => self::ATC,
            self::Triase => null,
        };
    }

    public function namaSistem(): ?string
    {
        return match ($this->sistemKode()) {
            self::SNOMED => 'SNOMED CT',
            self::LOINC => 'LOINC',
            self::ATC => 'ATC (rute)',
            default => null,
        };
    }

    /** Elemen FHIR tempat kode dipakai. */
    public function pemakaian(): string
    {
        return match ($this) {
            self::Kesadaran => 'Observation.valueCodeableConcept (tingkat kesadaran)',
            self::ObservasiVital, self::Nyeri => 'Observation.code + valueQuantity (category vital-signs)',
            self::ZonaAnatomi => 'bodySite (Observation/Condition/Procedure)',
            self::RuteObat => 'MedicationRequest.dosageInstruction.route',
            self::Triase => 'Acuan lokal (tidak ada kode nasional)',
        };
    }

    /** Observasi bernilai angka wajib punya satuan UCUM. */
    public function butuhSatuan(): bool
    {
        return $this === self::ObservasiVital || $this === self::Nyeri;
    }
}
