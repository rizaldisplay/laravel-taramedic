<?php

namespace App\Http\Resources\Pemasok;

use App\Models\SupplierProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupplierProduct */
class MappingResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'produkId' => (string) $this->drug_product_id,
            'produkNama' => $this->product?->name ?? '',
            'kodeProduk' => $this->product?->kode_lokal ?? '',
            'produkAktif' => (bool) $this->product?->is_active,
            'pemasokId' => (string) $this->supplier_id,
            'pemasokNama' => $this->supplier?->nama ?? '',
            'pemasokAktif' => (bool) $this->supplier?->is_active,
            'hargaBeli' => (float) $this->harga_beli,
            'satuan' => $this->satuan,
            'moq' => $this->moq,
            'leadTimeHari' => $this->lead_time_hari,
            'status' => $this->is_active ? 'aktif' : 'nonaktif',
        ];
    }
}
