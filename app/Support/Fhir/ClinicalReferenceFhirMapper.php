<?php

namespace App\Support\Fhir;

use App\Enums\Klinis\KelompokReferensiKlinis as K;
use App\Models\ClinicalReference;
use App\Support\Terminology\Loinc;
use App\Support\Terminology\Snomed;

/**
 * Kesiapan referensi klinis dipakai di resource SATUSEHAT (Observation, bodySite,
 * MedicationRequest.route). Belum ada pengiriman. Cocokkan dengan playbook terbaru.
 */
final class ClinicalReferenceFhirMapper
{
    public const STATUS_SIAP = 'siap';

    public const STATUS_PERLU_DILENGKAPI = 'perlu_dilengkapi';

    public const STATUS_LOKAL = 'lokal';

    /** @return array{system: string, code: string, display: string}|null */
    public function coding(ClinicalReference $r): ?array
    {
        $system = $r->kelompok->sistemKode();
        if (! $system || ! $r->kode_standar) {
            return null;
        }

        return ['system' => $system, 'code' => $r->kode_standar, 'display' => $r->display_standar ?: $r->nama];
    }

    /** @return list<string> */
    public function missing(ClinicalReference $r): array
    {
        $k = $r->kelompok;
        if ($k->sistemKode() === null) {
            return [];
        }

        $out = [];
        if (! $r->kode_standar) {
            $out[] = "Kode {$k->namaSistem()} belum diisi.";
        } elseif ($k->sistemKode() === K::LOINC && ! Loinc::isValid($r->kode_standar)) {
            $out[] = 'Kode LOINC tidak valid (check digit salah).';
        } elseif ($k->sistemKode() === K::SNOMED && ! Snomed::isConceptId($r->kode_standar)) {
            $out[] = 'Kode SNOMED CT tidak valid.';
        }
        if ($k->butuhSatuan() && ! $r->satuan_ucum) {
            $out[] = 'Satuan UCUM belum diisi (valueQuantity.code).';
        }
        if (! $r->is_active) {
            $out[] = 'Referensi nonaktif.';
        }

        return $out;
    }

    /** @return list<string> */
    public function warnings(ClinicalReference $r): array
    {
        $out = [];
        if ($r->kelompok->sistemKode() && $r->kode_standar && ! $r->display_standar) {
            $out[] = 'Display standar belum diisi; nama lokal dipakai sebagai display.';
        }
        if ($r->kelompok === K::RuteObat && $r->kode_standar === 'P') {
            $out[] = 'ATC hanya membedakan Parenteral (P); rute spesifik (IV/IM/SC) dicatat di teks dosis.';
        }

        return $out;
    }

    public function status(ClinicalReference $r): string
    {
        if ($r->kelompok->sistemKode() === null) {
            return self::STATUS_LOKAL;
        }

        return $this->missing($r) === [] ? self::STATUS_SIAP : self::STATUS_PERLU_DILENGKAPI;
    }

    /** Potongan FHIR tempat referensi dipakai. @return array<string, mixed>|null */
    public function preview(ClinicalReference $r): ?array
    {
        $coding = $this->coding($r);
        if (! $coding) {
            return null;
        }

        return match ($r->kelompok) {
            K::ObservasiVital, K::Nyeri => [
                'resourceType' => 'Observation',
                'status' => 'final',
                'category' => [['coding' => [[
                    'system' => 'http://terminology.hl7.org/CodeSystem/observation-category',
                    'code' => 'vital-signs',
                    'display' => 'Vital Signs',
                ]]]],
                'code' => ['coding' => [$coding]],
                'valueQuantity' => array_filter([
                    'value' => '{nilai}',
                    'unit' => $r->satuan,
                    'system' => K::UCUM,
                    'code' => $r->satuan_ucum,
                ]),
            ],
            K::Kesadaran => ['valueCodeableConcept' => ['coding' => [$coding]]],
            K::ZonaAnatomi => ['bodySite' => ['coding' => [$coding]]],
            K::RuteObat => ['dosageInstruction' => [['route' => ['coding' => [$coding]]]]],
            default => null,
        };
    }
}
