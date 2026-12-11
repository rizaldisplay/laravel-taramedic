<?php

namespace App\Support\Fhir;

use App\Enums\Radiologi\KebutuhanKontras;
use App\Models\RadiologyExam;
use App\Support\Radiologi\DicomModality;
use App\Support\Terminology\Loinc;
use App\Support\Terminology\Snomed;

/**
 * Template FHIR untuk order radiologi SATUSEHAT dari satu item katalog:
 * ServiceRequest (kategori SNOMED 363679005 "Imaging", code LOINC, bodySite SNOMED,
 * identifier ACSN untuk DICOM Router) dan ImagingStudy.modality (DICOM).
 * Nilai dalam <...> diisi saat order dibuat. Belum ada pengiriman.
 *
 * Eager load: kategori, modalitas, lokasiAnatomi, bahanKontras.
 */
final class RadiologyExamFhirMapper
{
    public const STATUS_SIAP = 'siap';

    public const STATUS_PERLU_DILENGKAPI = 'perlu_dilengkapi';

    /** @return array<string, mixed> */
    public function preview(RadiologyExam $e): array
    {
        $org = (string) config('satusehat.organization_id') ?: '<organization_id>';
        $site = $e->lokasiAnatomi;

        $serviceRequest = [
            'resourceType' => 'ServiceRequest',
            'identifier' => [
                ['system' => 'http://sys-ids.kemkes.go.id/servicerequest/'.$org, 'value' => '<nomor order>'],
                ['use' => 'usual', 'type' => ['coding' => [[
                    'system' => 'http://terminology.hl7.org/CodeSystem/v2-0203', 'code' => 'ACSN',
                ]]], 'system' => 'http://sys-ids.kemkes.go.id/acsn/'.$org, 'value' => '<accession number>'],
            ],
            'status' => 'active',
            'intent' => 'original-order',
            'priority' => 'routine',
            'category' => [['coding' => [[
                'system' => Snomed::SYSTEM, 'code' => '363679005', 'display' => 'Imaging',
            ]]]],
            'code' => array_filter([
                'coding' => $e->loinc_code ? [[
                    'system' => Loinc::SYSTEM, 'code' => $e->loinc_code, 'display' => $e->loinc_display,
                ]] : null,
                'text' => $e->nama,
            ]),
            'subject' => ['reference' => 'Patient/<IHS pasien>'],
            'encounter' => ['reference' => 'Encounter/<id kunjungan>'],
            'requester' => ['reference' => 'Practitioner/<IHS dokter>'],
            'performer' => [['reference' => 'Organization/'.$org]],
        ];

        if ($site?->kode_standar) {
            $serviceRequest['bodySite'] = [[
                'coding' => [['system' => Snomed::SYSTEM, 'code' => $site->kode_standar, 'display' => $site->display_standar]],
                'text' => $site->nama,
            ]];
        }
        if ($e->butuh_lateralitas) {
            $serviceRequest['note'] = [['text' => 'Sisi (kanan/kiri/bilateral) wajib dipilih saat order.']];
        }

        $out = [
            'serviceRequest' => $serviceRequest,
            'imagingStudyModality' => [
                'system' => DicomModality::SYSTEM,
                'code' => $e->modalitas?->kode_standar,
                'display' => DicomModality::display($e->modalitas?->kode_standar),
            ],
        ];

        if ($e->icd9cm_code) {
            $out['procedureCode'] = [
                'system' => 'http://hl7.org/fhir/sid/icd-9-cm',
                'code' => $e->icd9cm_code,
                'display' => $e->nama,
            ];
        }
        if ($e->kontras !== KebutuhanKontras::Tanpa && $e->bahanKontras) {
            $out['medicationKontras'] = array_filter([
                'system' => $e->bahanKontras->kode_standar ? 'http://sys-ids.kemkes.go.id/kfa' : null,
                'code' => $e->bahanKontras->kode_standar,
                'display' => $e->bahanKontras->display_standar ?: $e->bahanKontras->nama,
            ]);
        }

        return $out;
    }

    /** Kendala yang membuat ServiceRequest/ImagingStudy ditolak SATUSEHAT. @return list<string> */
    public function missing(RadiologyExam $e): array
    {
        $out = [];
        if (! $e->loinc_code) {
            $out[] = 'Kode LOINC belum dipetakan (wajib untuk ServiceRequest.code).';
        } elseif (! Loinc::isValid($e->loinc_code)) {
            $out[] = 'Kode LOINC tidak valid (check digit salah).';
        }
        if (! $e->modalitas?->kode_standar || DicomModality::display($e->modalitas->kode_standar) === null) {
            $out[] = 'Modalitas belum memiliki kode DICOM yang valid.';
        } elseif (! $e->modalitas->is_active) {
            $out[] = 'Modalitas pemeriksaan ini sudah nonaktif.';
        }
        if ($e->kontras === KebutuhanKontras::Dengan && ! $e->bahan_kontras_id) {
            $out[] = 'Pemeriksaan dengan kontras belum memiliki bahan kontras.';
        }

        return $out;
    }

    /** Saran pelengkap (tidak menggagalkan pengiriman). @return list<string> */
    public function warnings(RadiologyExam $e): array
    {
        $out = [];
        if (! $e->lokasiAnatomi?->kode_standar) {
            $out[] = 'Lokasi anatomi (SNOMED CT) belum diisi; bodySite tidak dikirim.';
        }
        if ($e->kontras !== KebutuhanKontras::Tanpa && $e->bahanKontras && ! $e->bahanKontras->kode_standar) {
            $out[] = 'Bahan kontras belum memiliki kode KFA (dibutuhkan untuk pencatatan pemberian obat/BMHP).';
        }
        if (! $e->icd9cm_code) {
            $out[] = 'Kode tindakan ICD-9-CM belum diisi (dipakai resource Procedure & klaim).';
        }
        if (! config('satusehat.organization_id')) {
            $out[] = 'SATUSEHAT_ORGANIZATION_ID belum dikonfigurasi di server.';
        }

        return $out;
    }

    public function status(RadiologyExam $e): string
    {
        return $this->missing($e) === [] ? self::STATUS_SIAP : self::STATUS_PERLU_DILENGKAPI;
    }
}
