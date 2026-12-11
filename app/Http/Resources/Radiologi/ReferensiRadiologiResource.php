<?php

namespace App\Http\Resources\Radiologi;

use App\Enums\Radiologi\RuteKontras;
use App\Models\RadiologyReference;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RadiologyReference  Eager load: parent, updater */
class ReferensiRadiologiResource extends JsonResource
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
            'kodeStandar' => $this->kode_standar,
            'displayStandar' => $this->display_standar,
            'sistemKode' => $this->jenis->sistemKode(),
            'modalitas' => $this->parent ? ['id' => $this->parent->id, 'kode' => $this->parent->kode, 'nama' => $this->parent->nama] : null,
            'rute' => $meta['rute'] ?? null,
            'ruteLabel' => isset($meta['rute']) ? RuteKontras::tryFrom($meta['rute'])?->label() : null,
            'merkTipe' => $meta['merkTipe'] ?? null,
            'nomorSeri' => $meta['nomorSeri'] ?? null,
            'aeTitle' => $meta['aeTitle'] ?? null,
            'satuan' => $meta['satuan'] ?? null,
            'tipeInput' => $meta['tipeInput'] ?? null,
            'aktif' => $this->is_active,
            'urutan' => $this->urutan,
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
            'diperbaruiOleh' => $this->updater?->name,
        ];
    }
}
