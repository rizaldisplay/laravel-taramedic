<?php

namespace App\Http\Resources\Farmasi;

use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DrugProduct  Eager load: manufacturerRef, packagings; relasi semu `kesiapan` diisi ProdukFarmasiService. */
class ProdukFarmasiResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kfaCode' => $this->kfa_code,
            'kodeLokal' => $this->kode_lokal,
            'nama' => $this->name,
            'namaGenerik' => $this->generic_name,
            'merek' => $this->brand_name,
            'kelas' => $this->kelas,
            'bahanAktif' => $this->active_ingredient,
            'kekuatan' => $this->strength,
            'satuanKekuatan' => $this->strength_unit,
            'bentukSediaan' => $this->dosage_form,
            'golongan' => $this->golongan,
            'kategori' => $this->kategori,
            'produsenId' => $this->manufacturer_id,
            'produsen' => $this->manufacturerRef?->nama ?? $this->manufacturer,
            'statusFormularium' => $this->formulary_status->value,
            'jenisProduk' => $this->jenis_produk,
            'nomorRegistrasi' => $this->registration_number,
            'satuanDasar' => $this->satuan_dasar,
            'rute' => array_values(array_filter(array_map(fn ($r) => is_array($r) ? ($r['label'] ?? null) : null, $this->routes ?? []))),
            'status' => $this->is_active ? 'Aktif' : 'Diarsipkan',
            'kemasan' => $this->relationLoaded('packagings')
                ? $this->packagings->map(fn (DrugProductPackaging $k) => [
                    'id' => $k->id,
                    'satuan' => $k->satuan,
                    'kode' => $k->kode,
                    'isi' => $k->isi,
                    'status' => $k->is_active ? 'Aktif' : 'Diarsipkan',
                ])->values()
                : [],
            'satusehat' => $this->relationLoaded('kesiapan') ? $this->getRelation('kesiapan') : null,
        ];
    }
}
