<?php

namespace App\Http\Resources\Sdmk;

use App\Models\HealthWorker;
use App\Services\Sdmk\SdmkRosterService;
use App\Support\SdmkMask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HealthWorker  (kontrak: SdmkListItem). NIK hanya tersamar (nikSamar).
 * Diisi oleh SdmkRosterService::query() (placements aktif + poli/facility, sips_count, sips_efektif_count).
 */
class SdmkListResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $roster = app(SdmkRosterService::class);
        // Label referensi dimuat sekali per request (bukan static: aman untuk Octane & test).
        if (! $request->attributes->has('sdmk.label')) {
            $request->attributes->set('sdmk.label', $roster->labelReferensi());
        }
        $label = $request->attributes->get('sdmk.label');
        $placement = $this->relationLoaded('placements') ? $this->placements->first() : null;

        return [
            'id' => $this->id,
            'sdmkId' => $this->sdmk_code,
            'namaLengkap' => $this->displayName(),
            'nikSamar' => SdmkMask::nik((string) $this->nik),
            'jenisKelamin' => $this->jenis_kelamin?->value,
            'jenisSdmk' => $this->jenis_sdmk,
            'profesi' => (string) $this->profesi,
            'profesiLabel' => $label['profesi'][$this->profesi] ?? (string) $this->profesi,
            'kompetensi' => $this->kompetensi_utama,
            'kompetensiLabel' => $this->kompetensi_utama ? ($label['kompetensi'][$this->kompetensi_utama] ?? $this->kompetensi_utama) : null,
            'spesialisasi' => $this->spesialisasi,
            'status' => $this->status->value,
            'statusIzin' => $this->license_status->value,
            'statusSip' => $this->sips_count !== null ? $roster->statusSip($this->resource) : null,
            'jumlahSip' => (int) ($this->sips_count ?? 0),
            'nomorStr' => $this->str_number,
            'nomorIhs' => $this->ihs_number,
            'unitPoli' => $placement?->poli?->name,
            'poliId' => $placement?->poli_id,
            'tempatPraktikUtama' => $placement?->facility?->name,
            'statusIhs' => $this->ihs_status->value,
            'isTestData' => (bool) $this->is_test_data,
            'identitasLengkap' => $this->identitasLengkap(),
            'inisial' => collect(preg_split('/\s+/', trim($this->nama_lengkap)))
                ->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode(''),
        ];
    }
}
