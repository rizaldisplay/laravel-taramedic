<?php

namespace App\Http\Resources\Gudang;

use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Warehouse */
class GudangResource extends JsonResource
{
    public static $wrap = null;

    /** @param  array<string, true>|null  $dipakai  nama gudang (huruf kecil) yang sudah dirujuk dokumen; null = tidak dihitung */
    public function __construct($resource, private readonly ?array $dipakai = null)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'tipe' => $this->tipe->value,
            'tipeLabel' => $this->tipe->label(),
            'lokasi' => $this->lokasi,
            'catatan' => $this->catatan,
            'status' => $this->is_active ? 'aktif' : 'nonaktif',
            // Hapus permanen hanya untuk gudang yang belum pernah dipakai dokumen/buku stok.
            'dipakai' => $this->when($this->dipakai !== null, fn () => isset($this->dipakai[mb_strtolower($this->nama)])),
        ];
    }
}
