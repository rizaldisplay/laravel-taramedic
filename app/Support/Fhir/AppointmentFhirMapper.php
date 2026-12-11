<?php

namespace App\Support\Fhir;

use App\Enums\Appointment\AppointmentStatus;
use App\Models\Appointment;

/**
 * Representasi FHIR R4 `Appointment` untuk SATUSEHAT (acuan struktur & kesiapan data).
 * Belum ada pengiriman ke SATUSEHAT: kelas ini hanya membentuk payload dan melaporkan
 * data yang belum lengkap. Sebelum sinkronisasi, cocokkan sistem identifier dengan
 * playbook SATUSEHAT terbaru (polanya mengikuti identifier Encounter).
 *
 * Eager load: patient, doctor.healthWorker, location.
 */
final class AppointmentFhirMapper
{
    public const TIMEZONE_OFFSET = '+07:00';

    /** @return array<string, mixed> */
    public function toResource(Appointment $a): array
    {
        $tanggal = $a->tanggal->format('Y-m-d');
        $org = (string) config('satusehat.organization_id');

        $resource = [
            'resourceType' => 'Appointment',
            'identifier' => [[
                'system' => 'http://sys-ids.kemkes.go.id/appointment/'.$org,
                'value' => $a->kode,
            ]],
            'status' => $a->status->value,
            'appointmentType' => ['coding' => [[
                'system' => $a->appointment_type::SYSTEM,
                'code' => $a->appointment_type->value,
                'display' => $a->appointment_type->display(),
            ]]],
            'start' => $tanggal.'T'.$a->jamMulai().':00'.self::TIMEZONE_OFFSET,
            'end' => $tanggal.'T'.$a->jamSelesai().':00'.self::TIMEZONE_OFFSET,
            'minutesDuration' => $a->durasi_menit,
            'created' => $a->created_at?->toIso8601String(),
            'participant' => array_values(array_filter([
                $this->participant('Patient', $a->patient?->ihs_number, $a->patient?->nama_lengkap),
                $this->participant('Practitioner', $a->doctor?->healthWorker?->ihs_number, $a->doctor?->displayName()),
                $a->location ? $this->participant('Location', null, $a->location->name) : null,
            ])),
        ];

        if ($a->catatan) {
            $resource['comment'] = $a->catatan;
        }
        if ($a->status === AppointmentStatus::Cancelled && $a->alasan_batal) {
            $resource['cancelationReason'] = ['text' => $a->alasan_batal];
        }

        return $resource;
    }

    /** Daftar kendala sebelum bisa dikirim ke SATUSEHAT (kosong = siap). @return list<string> */
    public function missing(Appointment $a): array
    {
        return array_values(array_filter([
            $a->patient?->ihs_number ? null : 'IHS pasien belum ada',
            $a->doctor?->healthWorker?->ihs_number ? null : 'IHS dokter belum ada',
            config('satusehat.organization_id') ? null : 'Organization ID belum diatur',
        ]));
    }

    /** @return array<string, mixed> */
    private function participant(string $type, ?string $ihs, ?string $display): array
    {
        $actor = array_filter([
            'reference' => $ihs ? $type.'/'.$ihs : null,
            'display' => $display,
        ]);

        return ['actor' => $actor, 'required' => 'required', 'status' => 'accepted'];
    }
}
