<?php

namespace App\Http\Resources\Laboratorium;

use App\Models\LabReferenceRange;
use App\Models\LabTest;
use App\Support\Fhir\LabTestFhirMapper;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LabTest  Ambil lewat MasterLaboratoriumService (RELATIONS). */
class PemeriksaanLabResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $mapper = app(LabTestFhirMapper::class);
        $ref = fn ($m) => $m ? ['id' => $m->id, 'kode' => $m->kode, 'nama' => $m->nama, 'aktif' => $m->is_active] : null;

        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'deskripsi' => $this->deskripsi,
            'kategori' => $ref($this->kategori),
            'spesimen' => $this->spesimen ? $ref($this->spesimen) + ['snomedCode' => $this->spesimen->snomed_code] : null,
            'jenisHasil' => $this->jenis_hasil->value,
            'jenisHasilLabel' => $this->jenis_hasil->label(),
            'metode' => $this->metode,
            'waktuMenit' => $this->waktu_menit,
            'tampilPermintaan' => $this->tampil_permintaan,
            'satuan' => $this->satuan,
            'status' => $this->is_active ? 'aktif' : 'nonaktif',
            'loinc' => [
                'code' => $this->loinc_code,
                'display' => $this->loinc_display,
                'status' => $this->loinc_status->value,
                'divalidasiPada' => $this->loinc_divalidasi_at?->toIso8601String(),
            ],
            'rujukan' => $this->rujukan->map(fn (LabReferenceRange $r) => [
                'id' => $r->id,
                'kelompok' => $r->kelompok,
                'nilaiNormal' => $r->nilai_normal,
                'batasBawah' => $r->batas_bawah,
                'batasAtas' => $r->batas_atas,
                'satuan' => $r->satuan,
                'nilaiKritis' => $r->nilai_kritis,
            ])->values(),
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
            'diperbaruiOleh' => $this->updater?->name,
            'satuSehat' => [
                'status' => $mapper->status($this->resource),
                'kendala' => $mapper->missing($this->resource),
                'peringatan' => $mapper->warnings($this->resource),
            ],
        ];
    }
}
