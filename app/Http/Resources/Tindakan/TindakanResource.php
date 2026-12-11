<?php

namespace App\Http\Resources\Tindakan;

use App\Enums\Tarif\Penjamin;
use App\Models\Procedure;
use App\Services\Tindakan\MasterTindakanService;
use App\Support\Fhir\ProcedureFhirMapper;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Procedure  Ambil lewat MasterTindakanService (RELATIONS). */
class TindakanResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $mapper = app(ProcedureFhirMapper::class);
        $profesi = app(MasterTindakanService::class)->profesiLabel();
        $umum = $this->tarifBerlaku(Penjamin::Umum);
        $bpjs = $this->tarifBerlaku(Penjamin::Bpjs);

        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'kategori' => $this->kategori->value,
            'kategoriLabel' => $this->kategori->label(),
            'ringkasan' => $this->ringkasan,
            'status' => $this->is_active ? 'aktif' : 'nonaktif',
            'unit' => $this->poli ? ['id' => $this->poli->id, 'kode' => $this->poli->kode, 'nama' => $this->poli->name] : null,
            'profesi' => collect($this->profesi ?? [])->map(fn (string $v) => ['value' => $v, 'label' => $profesi[$v] ?? $v])->values(),
            'icd9cm' => ['code' => $this->icd9cm_code, 'versi' => $this->icd9cm_versi, 'display' => $this->icd9cm_display],
            'kptlCode' => $this->kptl_code,
            'snomed' => ['code' => $this->snomed_code, 'display' => $this->snomed_display],
            'mappingStatus' => $this->mapping_status->value,
            'billable' => $this->billable,
            'butuhBmhp' => $this->butuh_bmhp,
            'tarifUmum' => $umum ? (float) $umum->nominal : null,
            'tarifBpjs' => $bpjs ? (float) $bpjs->nominal : null,
            'tarifBerlakuMulai' => $umum?->berlaku_mulai?->toDateString(),
            'sumber' => $this->sumber,
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
            'diperbaruiOleh' => $this->updater?->name,
            'satuSehat' => [
                'status' => $mapper->status($this->resource),
                'kendala' => $mapper->missing($this->resource),
                'peringatan' => $mapper->warnings($this->resource),
                'category' => $mapper->category($this->resource),
                'coding' => $mapper->codings($this->resource),
            ],
        ];
    }
}
