<?php

namespace App\Http\Resources\DivisiJabatan;

use App\Models\SdmkReference;
use App\Services\Sdmk\DivisiJabatanService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * Item Master Divisi / Jabatan (bentuk = MasterDivisiItem / MasterJabatanItem frontend).
 *
 * @mixin SdmkReference
 */
class DivisiJabatanResource extends JsonResource
{
    /** Item tunggal tanpa pembungkus `data` (sama seperti Loket/Lokasi). */
    public static $wrap = null;

    /** @var Collection<string, SdmkReference> divisi induk per value (hanya untuk jabatan) */
    public static Collection $divisi;

    public function toArray(Request $request): array
    {
        $item = [
            'id' => (string) $this->id,
            'kode' => DivisiJabatanService::kode($this->resource),
            'nama' => $this->label,
            'keterangan' => $this->description,
            'status' => $this->is_active ? 'aktif' : 'nonaktif',
        ];

        if ($this->type === 'jabatan') {
            $d = $this->parent_value ? (self::$divisi ?? collect())->get($this->parent_value) : null;
            $item += [
                'divisiId' => $d ? (string) $d->id : '',
                'namaDivisi' => $d?->label ?? '',
                'divisiAktif' => (bool) $d?->is_active,
            ];
        }

        return $item;
    }
}
