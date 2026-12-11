<?php

namespace App\Support\Fhir;

use App\Enums\Referral\ReferralDirection;
use App\Models\Referral;

/**
 * Representasi FHIR R4 `ServiceRequest` (kategori SNOMED 3457005 "Patient referral") untuk SATUSEHAT.
 * Hanya rujukan KELUAR yang dikirim oleh klinik ini (klinik = requester); rujukan masuk
 * dikirim oleh faskes pengirim dan di sini hanya dicatat.
 *
 * Belum ada pengiriman: kelas ini membentuk payload & melaporkan data yang belum lengkap.
 * Cocokkan sistem identifier dan kode layanan dengan playbook SATUSEHAT terbaru sebelum sinkronisasi.
 *
 * Eager load: patient, doctor.healthWorker, asal.
 */
final class ReferralFhirMapper
{
    public const ICD10_SYSTEM = 'http://hl7.org/fhir/sid/icd-10';

    public const SNOMED_SYSTEM = 'http://snomed.info/sct';

    /** @return array<string, mixed> */
    public function toResource(Referral $r): array
    {
        $org = (string) config('satusehat.organization_id');
        $keluar = $r->arah === ReferralDirection::Keluar;

        $resource = [
            'resourceType' => 'ServiceRequest',
            'identifier' => [[
                'system' => 'http://sys-ids.kemkes.go.id/servicerequest/'.$org,
                'value' => $r->nomor,
            ]],
            'status' => $r->status->fhir(),
            'intent' => 'order',
            'category' => [['coding' => [[
                'system' => self::SNOMED_SYSTEM, 'code' => '3457005', 'display' => 'Patient referral',
            ]]]],
            'priority' => $r->prioritas->value,
            'code' => ['text' => $r->layanan_tujuan ?: 'Rujukan pasien'],
            'subject' => array_filter([
                'reference' => $r->patient?->ihs_number ? 'Patient/'.$r->patient->ihs_number : null,
                'display' => $r->patient?->nama_lengkap,
            ]),
            'authoredOn' => $r->tanggal_rujukan->format('Y-m-d'),
            'requester' => $keluar
                ? array_filter([
                    'reference' => $r->doctor?->healthWorker?->ihs_number ? 'Practitioner/'.$r->doctor->healthWorker->ihs_number : null,
                    'display' => $r->doctor?->displayName(),
                ])
                : array_filter(['reference' => $r->faskes_ihs ? 'Organization/'.$r->faskes_ihs : null, 'display' => $r->faskes_nama]),
            'performer' => [$keluar
                ? array_filter(['reference' => $r->faskes_ihs ? 'Organization/'.$r->faskes_ihs : null, 'display' => $r->faskes_nama])
                : array_filter(['reference' => $org ? 'Organization/'.$org : null])],
        ];

        if ($r->tanggal_rencana) {
            $resource['occurrenceDateTime'] = $r->tanggal_rencana->format('Y-m-d');
        }
        if ($r->diagnosis_kode) {
            $resource['reasonCode'] = [[
                'coding' => [['system' => self::ICD10_SYSTEM, 'code' => $r->diagnosis_kode, 'display' => $r->diagnosis_nama]],
                'text' => $r->alasan,
            ]];
        }
        if ($r->asal) {
            $resource['basedOn'] = [$r->asal->satusehat_id
                ? ['reference' => 'ServiceRequest/'.$r->asal->satusehat_id]
                : ['identifier' => ['value' => $r->asal->nomor_surat_asal ?: $r->asal->nomor]]];
        }
        if ($r->catatan) {
            $resource['note'] = [['text' => $r->catatan]];
        }

        return $resource;
    }

    /** Kendala sebelum rujukan keluar bisa dikirim (kosong = siap). @return list<string> */
    public function missing(Referral $r): array
    {
        if ($r->arah !== ReferralDirection::Keluar) {
            return [];
        }

        return array_values(array_filter([
            $r->patient?->ihs_number ? null : 'IHS pasien belum ada',
            $r->doctor?->healthWorker?->ihs_number ? null : 'IHS dokter perujuk belum ada',
            $r->faskes_ihs ? null : 'ID SATUSEHAT faskes tujuan belum diisi',
            $r->diagnosis_kode ? null : 'Diagnosis ICD-10 belum diisi',
            config('satusehat.organization_id') ? null : 'Organization ID belum diatur',
        ]));
    }
}
