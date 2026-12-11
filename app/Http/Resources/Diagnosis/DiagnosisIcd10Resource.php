<?php

namespace App\Http\Resources\Diagnosis;

use App\Models\Icd10Code;
use App\Support\Fhir\Icd10FhirMapper;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Icd10Code  Ambil lewat MasterDiagnosisService (withPunyaSubkode + RELATIONS). */
class DiagnosisIcd10Resource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $mapper = app(Icd10FhirMapper::class);

        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'terminologi' => $this->terminologi,
            'versi' => $this->versi,
            'diagnosis' => $this->nama,
            'definisi' => $this->definisi,
            'status' => $this->is_active ? 'aktif' : 'nonaktif',
            'mappingStatus' => $this->mapping_status->value,
            'mappingDivalidasiPada' => $this->mapping_divalidasi_at?->toIso8601String(),
            'mappingDivalidasiOleh' => $this->validator?->name,
            'sumber' => $this->sumber,
            'dibuatPada' => $this->created_at?->toIso8601String(),
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
            'diperbaruiOleh' => $this->updater?->name,
            'satuSehat' => [
                'status' => $mapper->status($this->resource),
                'kendala' => $mapper->missing($this->resource),
                'peringatan' => $mapper->warnings($this->resource),
                'coding' => $mapper->coding($this->resource),
            ],
        ];
    }
}
