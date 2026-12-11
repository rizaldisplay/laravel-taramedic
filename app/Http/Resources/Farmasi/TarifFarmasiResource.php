<?php

namespace App\Http\Resources\Farmasi;

use App\Models\DrugPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DrugPrice  Eager load: product */
class TarifFarmasiResource extends JsonResource
{
    public static $wrap = null;

    public static function statusOf(DrugPrice $p): string
    {
        return $p->diarsipkan_at ? 'Diarsipkan' : ($p->is_active ? 'Aktif' : 'Nonaktif');
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'produkId' => (int) $this->drug_product_id,
            'kodeObat' => $this->product->kode_lokal,
            'namaObat' => $this->product->name,
            'penjamin' => $this->penjamin->value,
            'satuan' => $this->satuan,
            'tarif' => (int) $this->tarif,
            'diskonPersen' => (float) $this->diskon_persen,
            'pajakPersen' => (float) $this->pajak_persen,
            'jenisPajak' => $this->jenis_pajak,
            'perlakuanPajak' => $this->perlakuan_pajak,
            'berlakuMulai' => substr((string) $this->berlaku_mulai, 0, 10),
            'berlakuSampai' => $this->berlaku_sampai ? substr((string) $this->berlaku_sampai, 0, 10) : null,
            'sumber' => $this->sumber,
            'catatan' => $this->catatan,
            'status' => self::statusOf($this->resource),
        ];
    }
}
