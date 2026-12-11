<?php

namespace App\Support\Fhir;

use App\Enums\Laboratorium\JenisHasilLab;
use App\Enums\Laboratorium\StatusPemetaanLoinc;
use App\Models\LabReferenceRange;
use App\Models\LabTest;
use App\Support\Terminology\Loinc;
use App\Support\Terminology\Snomed;

/**
 * Pemakaian item lab di SATUSEHAT: ServiceRequest (category SNOMED 108252007 "Laboratory procedure",
 * code LOINC), Specimen.type (SNOMED CT dari master spesimen), Observation (category `laboratory`,
 * code LOINC, value[x] sesuai jenis hasil, satuan UCUM, referenceRange). Nilai <...> diisi saat order.
 * Belum ada pengiriman; cocokkan dengan playbook laboratorium terbaru.
 *
 * Eager load: kategori, spesimen, rujukan.
 */
final class LabTestFhirMapper
{
    public const STATUS_SIAP = 'siap';

    public const STATUS_PERLU_DILENGKAPI = 'perlu_dilengkapi';

    public const UCUM = 'http://unitsofmeasure.org';

    /** @return array{system: string, code: string, display: string}|null */
    public function loincCoding(LabTest $t): ?array
    {
        return $t->loinc_code
            ? ['system' => Loinc::SYSTEM, 'code' => $t->loinc_code, 'display' => $t->loinc_display ?: $t->nama]
            : null;
    }

    /** @return array<string, mixed> */
    public function preview(LabTest $t): array
    {
        $code = array_filter(['coding' => ($c = $this->loincCoding($t)) ? [$c] : null, 'text' => $t->nama]);
        $sp = $t->spesimen;

        $observation = [
            'resourceType' => 'Observation',
            'status' => 'final',
            'category' => [['coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/observation-category',
                'code' => 'laboratory', 'display' => 'Laboratory',
            ]]]],
            'code' => $code,
            'subject' => ['reference' => 'Patient/<IHS pasien>'],
            'encounter' => ['reference' => 'Encounter/<id kunjungan>'],
            'specimen' => ['reference' => 'Specimen/<id spesimen>'],
            'basedOn' => [['reference' => 'ServiceRequest/<id order>']],
            $t->jenis_hasil->fhirValue() => match ($t->jenis_hasil) {
                JenisHasilLab::Numerik => array_filter(['value' => '<hasil>', 'unit' => $t->satuan, 'system' => $t->satuan ? self::UCUM : null, 'code' => $t->satuan]),
                JenisHasilLab::Kualitatif => ['coding' => [['system' => Snomed::SYSTEM, 'code' => '<SNOMED hasil, mis. 131194007 Non-Reactive>']]],
                JenisHasilLab::Teks => '<hasil deskriptif>',
            },
        ];
        if ($rr = $this->referenceRanges($t)) {
            $observation['referenceRange'] = $rr;
        }

        return [
            'serviceRequest' => [
                'resourceType' => 'ServiceRequest',
                'status' => 'active',
                'intent' => 'original-order',
                'category' => [['coding' => [['system' => Snomed::SYSTEM, 'code' => '108252007', 'display' => 'Laboratory procedure']]]],
                'code' => $code,
                'subject' => ['reference' => 'Patient/<IHS pasien>'],
                'encounter' => ['reference' => 'Encounter/<id kunjungan>'],
                'requester' => ['reference' => 'Practitioner/<IHS dokter>'],
            ],
            'specimen' => [
                'resourceType' => 'Specimen',
                'type' => array_filter([
                    'coding' => $sp?->snomed_code ? [['system' => Snomed::SYSTEM, 'code' => $sp->snomed_code, 'display' => $sp->snomed_display ?: $sp->nama]] : null,
                    'text' => $sp?->nama,
                ]),
                'collection' => ['collectedDateTime' => '<waktu pengambilan>'],
                'request' => [['reference' => 'ServiceRequest/<id order>']],
            ],
            'observation' => $observation,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function referenceRanges(LabTest $t): array
    {
        return $t->rujukan->map(function (LabReferenceRange $r) use ($t) {
            $unit = $r->satuan ?: $t->satuan;
            $q = fn (?float $v) => $v === null ? null : array_filter(['value' => $v, 'unit' => $unit, 'system' => $unit ? self::UCUM : null, 'code' => $unit], fn ($x) => $x !== null);

            return array_filter([
                'low' => $t->jenis_hasil === JenisHasilLab::Numerik ? $q($r->batas_bawah) : null,
                'high' => $t->jenis_hasil === JenisHasilLab::Numerik ? $q($r->batas_atas) : null,
                'text' => trim("{$r->kelompok}: {$r->nilai_normal}"),
            ]);
        })->values()->all();
    }

    /** Kendala yang membuat order/hasil ditolak SATUSEHAT. @return list<string> */
    public function missing(LabTest $t): array
    {
        $out = [];
        if (! $t->loinc_code) {
            $out[] = 'Kode LOINC belum dipetakan (wajib untuk ServiceRequest.code dan Observation.code).';
        } elseif (! Loinc::isValid($t->loinc_code)) {
            $out[] = 'Kode LOINC tidak valid (check digit salah).';
        }
        if ($t->jenis_hasil === JenisHasilLab::Numerik && ! $t->satuan) {
            $out[] = 'Satuan (UCUM) belum diisi untuk hasil numerik (Observation.valueQuantity.unit).';
        }
        if (! $t->spesimen?->snomed_code) {
            $out[] = 'Spesimen belum memiliki kode SNOMED CT (Specimen.type).';
        } elseif (! Snomed::isConceptId($t->spesimen->snomed_code)) {
            $out[] = 'Kode SNOMED CT spesimen tidak valid.';
        }
        if (! $t->is_active) {
            $out[] = 'Item pemeriksaan nonaktif.';
        }

        return $out;
    }

    /** Saran pelengkap (tidak menggagalkan pengiriman). @return list<string> */
    public function warnings(LabTest $t): array
    {
        $out = [];
        if ($t->loinc_status !== StatusPemetaanLoinc::TerpetakanLokal) {
            $out[] = 'Pemetaan LOINC belum divalidasi lokal.';
        }
        if ($t->rujukan->isEmpty()) {
            $out[] = 'Rentang rujukan belum diatur (Observation.referenceRange & interpretasi).';
        } elseif ($t->jenis_hasil === JenisHasilLab::Numerik && $t->rujukan->every(fn ($r) => $r->batas_bawah === null && $r->batas_atas === null)) {
            $out[] = 'Rentang rujukan numerik belum punya batas bawah/atas angka (interpretasi H/L tidak bisa otomatis).';
        }
        if ($t->kategori && ! $t->kategori->is_active) {
            $out[] = 'Kategori item ini sudah nonaktif.';
        }
        if ($t->spesimen && ! $t->spesimen->is_active) {
            $out[] = 'Spesimen item ini sudah nonaktif.';
        }

        return $out;
    }

    public function status(LabTest $t): string
    {
        return $this->missing($t) === [] ? self::STATUS_SIAP : self::STATUS_PERLU_DILENGKAPI;
    }
}
