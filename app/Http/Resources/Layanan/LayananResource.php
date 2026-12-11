<?php

namespace App\Http\Resources\Layanan;

use App\Enums\Tarif\Penjamin;
use App\Models\ClinicService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ClinicService  Ambil lewat MasterLayananService (RELATIONS). */
class LayananResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $tarif = fn (Penjamin $j) => ($t = $this->tarifBerlaku($j)) ? (float) $t->nominal : null;

        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'deskripsi' => $this->deskripsi,
            'status' => $this->is_active ? 'aktif' : 'nonaktif',
            'tarifUmum' => $tarif(Penjamin::Umum),
            'tarifBpjs' => $tarif(Penjamin::Bpjs),
            'tarifAsuransi' => $tarif(Penjamin::Asuransi),
            'tarifBerlakuMulai' => $this->tarifBerlaku(Penjamin::Umum)?->berlaku_mulai?->toDateString(),
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
            'diperbaruiOleh' => $this->updater?->name,
        ];
    }
}
