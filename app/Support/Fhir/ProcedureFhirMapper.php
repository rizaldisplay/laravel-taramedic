<?php

namespace App\Support\Fhir;

use App\Enums\Tindakan\StatusMappingTindakan;
use App\Models\Procedure;
use App\Support\Terminology\Icd9cm;
use App\Support\Terminology\Snomed;

/**
 * Pemakaian master tindakan di SATUSEHAT `Procedure`: code = ICD-9-CM (+ SNOMED CT opsional),
 * category = SNOMED CT dari kategori. Belum ada pengiriman; cocokkan dengan playbook terbaru.
 */
final class ProcedureFhirMapper
{
    public const SNOMED = 'http://snomed.info/sct';

    public const STATUS_SIAP = 'siap';

    public const STATUS_PERLU_DILENGKAPI = 'perlu_dilengkapi';

    /** @return array{system: string, code: string, display: string} */
    public function category(Procedure $p): array
    {
        [$code, $display] = $p->kategori->snomed();

        return ['system' => self::SNOMED, 'code' => $code, 'display' => $display];
    }

    /** @return list<array{system: string, code: string, display: string}> */
    public function codings(Procedure $p): array
    {
        $out = [];
        if ($p->icd9cm_code) {
            $out[] = ['system' => Icd9cm::SYSTEM, 'code' => $p->icd9cm_code, 'display' => $p->icd9cm_display ?: $p->nama];
        }
        if ($p->snomed_code) {
            $out[] = ['system' => self::SNOMED, 'code' => $p->snomed_code, 'display' => $p->snomed_display ?: $p->nama];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function preview(Procedure $p): array
    {
        return [
            'resourceType' => 'Procedure',
            'status' => 'completed',
            'category' => ['coding' => [$this->category($p)], 'text' => $p->kategori->label()],
            'code' => ['coding' => $this->codings($p), 'text' => $p->nama],
            'subject' => ['reference' => 'Patient/{IHS pasien}'],
            'encounter' => ['reference' => 'Encounter/{id kunjungan}'],
            'performedPeriod' => ['start' => '{mulai}', 'end' => '{selesai}'],
            'performer' => [['actor' => ['reference' => 'Practitioner/{IHS tenaga kesehatan}']]],
        ];
    }

    /** @return list<string> */
    public function missing(Procedure $p): array
    {
        $out = [];
        if (! $p->icd9cm_code) {
            $out[] = 'Kode ICD-9-CM belum diisi (Procedure.code).';
        } elseif (! Icd9cm::isValid($p->icd9cm_code)) {
            $out[] = 'Format ICD-9-CM tidak valid (contoh: 89.7).';
        }
        if ($p->icd9cm_code && ! $p->icd9cm_display) {
            $out[] = 'Nama ICD-9-CM (display) belum diisi.';
        }
        if ($p->snomed_code && ! Snomed::isConceptId($p->snomed_code)) {
            $out[] = 'Kode SNOMED CT tidak valid.';
        }
        if (! $p->is_active) {
            $out[] = 'Tindakan nonaktif.';
        }

        return $out;
    }

    /** @return list<string> */
    public function warnings(Procedure $p): array
    {
        $out = [];
        if (! $p->snomed_code) {
            $out[] = 'SNOMED CT belum diisi (opsional, menambah ketepatan kode).';
        }
        if ($p->mapping_status !== StatusMappingTindakan::TervalidasiLokal) {
            $out[] = 'Mapping kode belum divalidasi lokal.';
        }
        if (empty($p->profesi)) {
            $out[] = 'Profesi berwenang belum diatur (Procedure.performer).';
        }

        return $out;
    }

    public function status(Procedure $p): string
    {
        return $this->missing($p) === [] ? self::STATUS_SIAP : self::STATUS_PERLU_DILENGKAPI;
    }
}
