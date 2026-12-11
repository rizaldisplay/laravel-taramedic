<?php

namespace App\Http\Resources\Farmasi;

use App\Models\PharmacyManufacturer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PharmacyManufacturer */
class ProdusenResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'negaraAsal' => $this->negara_asal,
            'telepon' => $this->telepon,
            'email' => $this->email,
            'alamat' => $this->alamat,
            'pemasokKode' => $this->pemasok_kode,
            'pemasokNama' => $this->pemasok_nama,
            'keterangan' => $this->keterangan,
            'status' => $this->is_active ? 'Aktif' : 'Nonaktif',
        ];
    }
}
