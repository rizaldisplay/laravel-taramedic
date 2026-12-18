<?php

namespace App\Http\Resources\SaldoBatch;

use App\Models\StockReservation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockReservation */
class ReservasiResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $lot = $this->lot;

        return [
            'id' => (string) $this->id,
            'referensiTipe' => $this->referensi_tipe,
            'referensiKode' => $this->referensi_kode,
            'catatan' => $this->catatan,
            'produk' => ['id' => (string) $lot->drug_product_id, 'kode' => $lot->product?->kode_lokal ?? '', 'nama' => $lot->product?->name ?? ''],
            'gudang' => $lot->gudang,
            'satuan' => $lot->satuan,
            'nomorBatch' => $lot->nomor_batch,
            'jumlah' => $this->jumlah,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'dibuatAt' => $this->created_at?->toIso8601String(),
            'dibuatOleh' => $this->pembuat?->name,
            'dilepasAt' => $this->dilepas_at?->toIso8601String(),
            'dilepasOleh' => $this->pelepas?->name,
            'alasanLepas' => $this->alasan_lepas,
        ];
    }
}
