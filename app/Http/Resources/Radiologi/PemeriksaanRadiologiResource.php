<?php

namespace App\Http\Resources\Radiologi;

use App\Models\RadiologyExam;
use App\Models\RadiologyReference;
use App\Support\Fhir\RadiologyExamFhirMapper;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RadiologyExam  Eager load: MasterRadiologiService::EXAM_RELATIONS */
class PemeriksaanRadiologiResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $ref = fn (?RadiologyReference $r) => $r ? [
            'id' => $r->id, 'kode' => $r->kode, 'nama' => $r->nama, 'kodeStandar' => $r->kode_standar, 'aktif' => $r->is_active,
        ] : null;
        $mapper = app(RadiologyExamFhirMapper::class);

        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'deskripsi' => $this->deskripsi,
            'kategori' => $ref($this->kategori),
            'modalitas' => $ref($this->modalitas),
            'lokasiAnatomi' => $ref($this->lokasiAnatomi),
            'proyeksiIds' => $this->proyeksi_ids ?? [],
            'kontras' => $this->kontras->value,
            'kontrasLabel' => $this->kontras->label(),
            'bahanKontras' => $ref($this->bahanKontras),
            'butuhLateralitas' => $this->butuh_lateralitas,
            'loincCode' => $this->loinc_code,
            'loincDisplay' => $this->loinc_display,
            'icd9cmCode' => $this->icd9cm_code,
            'persiapan' => $this->persiapan,
            'durasiMenit' => $this->durasi_menit,
            'aktif' => $this->is_active,
            'urutan' => $this->urutan,
            'satuSehat' => [
                'status' => $mapper->status($this->resource),
                'jumlahKendala' => count($mapper->missing($this->resource)),
            ],
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
            'diperbaruiOleh' => $this->updater?->name,
        ];
    }
}
