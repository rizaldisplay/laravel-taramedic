<?php

namespace App\Http\Resources\Loket;

use App\Models\Counter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Counter  (kontrak frontend: LoketItem) */
class LoketResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'nama' => $this->name,
            'tipe' => $this->tipe->value,
            'deskripsi' => $this->deskripsi,
            'status' => $this->is_active ? 'Aktif' : 'Nonaktif',
            'poliId' => $this->poli_id,
            'poliNama' => $this->poli?->name,
            'urutan' => (int) $this->sort_order,
            // Hanya bila dimuat (papan loket); klien lama mengabaikan field tambahan.
            'layanan' => $this->whenLoaded('services', fn () => $this->services
                ->map(fn ($s) => ['id' => $s->id, 'kode' => $s->code, 'nama' => $s->name, 'aktif' => (bool) $s->is_active])->values()),
            'dipakaiOleh' => $this->whenLoaded('claimedBy', fn () => $this->claimedBy
                ? ['nama' => $this->claimedBy->name, 'sejak' => $this->claimed_at?->toIso8601String()]
                : null),
            'dilayaniHariIni' => $this->when(isset($this->dilayani_hari_ini), fn () => (int) $this->dilayani_hari_ini),
        ];
    }
}
