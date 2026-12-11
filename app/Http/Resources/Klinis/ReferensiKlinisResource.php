<?php

namespace App\Http\Resources\Klinis;

use App\Models\ClinicalReference;
use App\Support\Fhir\ClinicalReferenceFhirMapper;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ClinicalReference */
class ReferensiKlinisResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $mapper = app(ClinicalReferenceFhirMapper::class);
        $k = $this->kelompok;

        return [
            'id' => $this->id,
            'kelompok' => $k->value,
            'kelompokLabel' => $k->label(),
            'kode' => $this->kode,
            'nama' => $this->nama,
            'deskripsi' => $this->deskripsi,
            'satuan' => $this->satuan,
            'satuanUcum' => $this->satuan_ucum,
            'tampilan' => $this->tampilan,
            'aktif' => $this->is_active,
            'standar' => [
                'nama' => $k->namaSistem(),
                'system' => $k->sistemKode(),
                'code' => $this->kode_standar,
                'display' => $this->display_standar,
            ],
            'satuSehat' => [
                'status' => $mapper->status($this->resource),
                'pemakaian' => $k->pemakaian(),
                'kendala' => $mapper->missing($this->resource),
                'peringatan' => $mapper->warnings($this->resource),
                'coding' => $mapper->coding($this->resource),
                'fhir' => $mapper->preview($this->resource),
            ],
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
        ];
    }
}
