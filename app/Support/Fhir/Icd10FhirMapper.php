<?php

namespace App\Support\Fhir;

use App\Enums\Diagnosis\StatusMapping;
use App\Models\Icd10Code;
use App\Support\Terminology\Icd10;

/**
 * Pemakaian kode ICD-10 di SATUSEHAT: Condition.code (category encounter-diagnosis) dan
 * Encounter.diagnosis. Kode master tidak didaftarkan ke SATUSEHAT; yang dicek di sini adalah
 * apakah kode layak dipakai saat Condition dikirim. Belum ada pengiriman.
 */
final class Icd10FhirMapper
{
    public const STATUS_SIAP = 'siap';

    public const STATUS_PERLU_DILENGKAPI = 'perlu_dilengkapi';

    /** @return array{system: string, code: string, display: string} */
    public function coding(Icd10Code $c): array
    {
        return ['system' => Icd10::SYSTEM, 'code' => $c->kode, 'display' => $c->nama];
    }

    /** Template pemakaian (subject/encounter diisi saat kunjungan). @return array<string, mixed> */
    public function preview(Icd10Code $c): array
    {
        return [
            'condition' => [
                'resourceType' => 'Condition',
                'clinicalStatus' => ['coding' => [[
                    'system' => 'http://terminology.hl7.org/CodeSystem/condition-clinical',
                    'code' => 'active',
                    'display' => 'Active',
                ]]],
                'category' => [['coding' => [[
                    'system' => 'http://terminology.hl7.org/CodeSystem/condition-category',
                    'code' => 'encounter-diagnosis',
                    'display' => 'Encounter Diagnosis',
                ]]]],
                'code' => ['coding' => [$this->coding($c)]],
                'subject' => ['reference' => 'Patient/{IHS pasien}'],
                'encounter' => ['reference' => 'Encounter/{id kunjungan}'],
            ],
            'encounterDiagnosis' => [
                'condition' => ['reference' => 'Condition/{id}', 'display' => $c->nama],
                'use' => ['coding' => [[
                    'system' => 'http://terminology.hl7.org/CodeSystem/diagnosis-role',
                    'code' => 'DD',
                    'display' => 'Discharge diagnosis',
                ]]],
                'rank' => 1,
            ],
        ];
    }

    /** @return list<string> */
    public function missing(Icd10Code $c): array
    {
        $out = [];
        if (! Icd10::isValid($c->kode)) {
            $out[] = 'Format kode tidak sesuai ICD-10 (contoh: A00 atau A00.0).';
        }
        if (trim((string) $c->nama) === '') {
            $out[] = 'Nama diagnosis (display) belum diisi.';
        }
        if (! $c->is_active) {
            $out[] = 'Kode nonaktif, tidak dapat dipakai untuk diagnosis baru.';
        }

        return $out;
    }

    /** @return list<string> */
    public function warnings(Icd10Code $c): array
    {
        $out = [];
        if ($c->terminologi !== Icd10::TERMINOLOGI_WHO) {
            $out[] = 'SATUSEHAT memakai ICD-10 WHO. Pastikan kode ini juga ada di ICD-10 WHO 2010.';
        }
        if ($c->punya_subkode) {
            $out[] = 'Kode kategori 3 karakter yang memiliki subkode. Gunakan subkode yang lebih spesifik bila tersedia.';
        }
        if ($c->mapping_status !== StatusMapping::TervalidasiLokal) {
            $out[] = 'Kode & display belum divalidasi dengan referensi ICD-10 WHO.';
        }

        return $out;
    }

    public function status(Icd10Code $c): string
    {
        return $this->missing($c) === [] ? self::STATUS_SIAP : self::STATUS_PERLU_DILENGKAPI;
    }
}
