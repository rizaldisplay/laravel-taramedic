<?php

namespace App\Http\Resources\Pemasok;

use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Supplier */
class PemasokResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'jenis' => $this->jenis->value,
            'jenisLabel' => $this->jenis->label(),
            'telepon' => $this->telepon,
            'email' => $this->email,
            'alamat' => $this->alamat,
            'tempoHari' => $this->tempo_hari,
            'status' => $this->is_active ? 'aktif' : 'nonaktif',
            'jumlahMappingAktif' => $this->whenCounted('jumlah_mapping_aktif'),
        ];
    }
}
