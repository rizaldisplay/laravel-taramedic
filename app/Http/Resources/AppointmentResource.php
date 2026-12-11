<?php

namespace App\Http\Resources;

use App\Models\Appointment;
use App\Support\Fhir\AppointmentFhirMapper;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bentuk = type `JadwalKunjungan` di frontend. Tanpa NIK/No. HP: cukup nama & No. RM.
 * Eager load: patient, poli, doctor.healthWorker, location, visit.
 *
 * @mixin Appointment
 */
class AppointmentResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $kendala = app(AppointmentFhirMapper::class)->missing($this->resource);

        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'tanggal' => $this->tanggal->format('Y-m-d'),
            'jamMulai' => $this->jamMulai(),
            'jamSelesai' => $this->jamSelesai(),
            'durasiMenit' => $this->durasi_menit,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'jenis' => $this->appointment_type->value,
            'jenisLabel' => $this->appointment_type->label(),
            'pasien' => [
                'id' => $this->patient_id,
                'nama' => $this->patient?->nama_lengkap,
                'nomorRM' => $this->patient?->nomor_rm,
            ],
            'poli' => ['id' => $this->poli_id, 'nama' => $this->poli?->name],
            'dokter' => ['id' => $this->doctor_id, 'nama' => $this->doctor?->displayName()],
            'lokasi' => $this->location?->name,
            'catatan' => $this->catatan,
            'alasanBatal' => $this->alasan_batal,
            'nomorKunjungan' => $this->visit?->nomor_kunjungan,
            'satuSehat' => [
                'siap' => $kendala === [],
                'kendala' => $kendala,
                'terkirim' => $this->satusehat_id !== null,
            ],
        ];
    }
}
