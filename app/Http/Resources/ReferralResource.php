<?php

namespace App\Http\Resources;

use App\Enums\Referral\ReferralDirection;
use App\Enums\Referral\ReferralStatus;
use App\Models\Referral;
use App\Support\Fhir\ReferralFhirMapper;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bentuk = type `Rujukan` di frontend. Tanpa NIK/No. HP.
 * Eager load: patient, poli, doctor.healthWorker, visit, asal, balasan, creator.
 *
 * @mixin Referral
 */
class ReferralResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $keluar = $this->arah === ReferralDirection::Keluar;
        $kendala = app(ReferralFhirMapper::class)->missing($this->resource);

        return [
            'id' => $this->id,
            'nomor' => $this->nomor,
            'arah' => $this->arah->value,
            'pasien' => ['id' => $this->patient_id, 'nama' => $this->patient?->nama_lengkap, 'nomorRM' => $this->patient?->nomor_rm],
            'poli' => $this->poli ? ['id' => $this->poli->id, 'nama' => $this->poli->name] : null,
            'dokter' => $this->doctor ? ['id' => $this->doctor->id, 'nama' => $this->doctor->displayName()] : null,
            'faskes' => ['nama' => $this->faskes_nama, 'kode' => $this->faskes_kode, 'ihs' => $this->faskes_ihs],
            'dokterEksternal' => $this->dokter_eksternal,
            'layananTujuan' => $this->layanan_tujuan,
            'nomorSuratAsal' => $this->nomor_surat_asal,
            'tanggalRujukan' => $this->tanggal_rujukan->format('Y-m-d'),
            'tanggalDiterima' => $this->tanggal_diterima?->format('Y-m-d'),
            'tanggalRencana' => $this->tanggal_rencana?->format('Y-m-d'),
            'prioritas' => $this->prioritas->value,
            'prioritasLabel' => $this->prioritas->label(),
            'diagnosis' => $this->diagnosis_kode ? ['kode' => $this->diagnosis_kode, 'nama' => $this->diagnosis_nama] : null,
            'alasan' => $this->alasan,
            'catatan' => $this->catatan,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'alasanStatus' => $this->alasan_status,
            'statusBerikutnya' => array_map(
                fn (ReferralStatus $s) => ['value' => $s->value, 'label' => $s->label()],
                $this->status->next($this->arah),
            ),
            'isRujukanBalik' => $this->rujukan_asal_id !== null,
            'rujukanAsal' => $this->asal ? ['id' => $this->asal->id, 'nomor' => $this->asal->nomor] : null,
            'rujukanBalik' => $this->whenLoaded('balasan', fn () => $this->balasan
                ->map(fn ($b) => ['id' => $b->id, 'nomor' => $b->nomor, 'status' => $b->status->label()])->values()),
            'nomorKunjungan' => $this->visit?->nomor_kunjungan,
            'dibuatOleh' => $this->creator?->name,
            'dibuatPada' => $this->created_at?->format('d-m-Y H:i'),
            'satuSehat' => [
                'dikirimKlinik' => $keluar,
                'siap' => $keluar && $kendala === [],
                'kendala' => $kendala,
                'terkirim' => $this->satusehat_id !== null,
            ],
        ];
    }
}
