<?php

namespace App\Http\Resources\Farmasi;

use App\Models\PharmacyReference;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PharmacyReference  Eager load: updater */
class ReferensiFarmasiResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $meta = $this->meta ?? [];

        return [
            'id' => $this->id,
            'jenis' => $this->jenis->value,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'keterangan' => $this->keterangan,
            'sistemKode' => $this->jenis->sistemKode(),
            'kategori' => $meta['kategori'] ?? null,
            'approvalRequired' => (bool) ($meta['approvalRequired'] ?? false),
            'doubleCheckRequired' => (bool) ($meta['doubleCheckRequired'] ?? false),
            'bentukSediaan' => $meta['bentukSediaan'] ?? null,
            'ringkasanBahan' => $meta['ringkasanBahan'] ?? null,
            'cakupan' => $meta['cakupan'] ?? null,
            'status' => $this->is_active ? 'aktif' : 'nonaktif',
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
            'diperbaruiOleh' => $this->updater?->name,
        ];
    }
}
