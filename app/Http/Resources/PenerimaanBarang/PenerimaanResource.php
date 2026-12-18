<?php

namespace App\Http\Resources\PenerimaanBarang;

use App\Enums\Pengadaan\StatusPenerimaan;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GoodsReceipt */
class PenerimaanResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['items.product:id,kode_lokal,name', 'pesanan:id,nomor', 'supplier:id,kode,nama', 'pembuat:id,name', 'pemosting:id,name']);
        $user = $request->user();
        $draft = $this->status === StatusPenerimaan::Draft;
        $sen = $this->items->sum(fn (GoodsReceiptItem $i) => $i->harga_satuan === null ? 0 : (int) round(((float) $i->harga_satuan) * 100) * $i->jumlah);

        return [
            'id' => (string) $this->id,
            'nomor' => $this->nomor,
            'sumber' => $this->purchase_order_id === null ? 'tanpa_po' : 'po',
            'pesanan' => $this->pesanan ? ['id' => (string) $this->pesanan->id, 'nomor' => $this->pesanan->nomor] : null,
            'pemasok' => ['id' => (string) $this->supplier_id, 'kode' => $this->supplier?->kode ?? '', 'nama' => $this->supplier?->nama ?? ''],
            'gudang' => $this->gudang,
            'tanggalTerima' => $this->tanggal_terima?->format('Y-m-d'),
            'nomorSuratJalan' => $this->nomor_surat_jalan,
            'catatan' => $this->catatan,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'jumlahItem' => $this->items->count(),
            'totalNilai' => $sen / 100,
            'items' => $this->items->map(fn (GoodsReceiptItem $i) => [
                'id' => (string) $i->id,
                'poItemId' => $i->purchase_order_item_id === null ? null : (string) $i->purchase_order_item_id,
                'produkId' => (string) $i->drug_product_id,
                'kodeProduk' => $i->product?->kode_lokal ?? '',
                'namaProduk' => $i->product?->name ?? '',
                'satuan' => $i->satuan,
                'nomorBatch' => $i->nomor_batch,
                'tanggalKedaluwarsa' => $i->tanggal_kedaluwarsa?->format('Y-m-d'),
                'jumlah' => $i->jumlah,
                'hargaSatuan' => $i->harga_satuan === null ? null : (float) $i->harga_satuan,
            ])->values(),
            'pembuat' => ['id' => (string) $this->created_by, 'nama' => $this->pembuat?->name ?? '-'],
            'dibuatPada' => $this->created_at?->toIso8601String(),
            'dipostingPada' => $this->diposting_at?->toIso8601String(),
            'dipostingOleh' => $this->pemosting?->name,
            'dibatalkanPada' => $this->dibatalkan_at?->toIso8601String(),
            'alasanBatal' => $this->alasan_batal,
            'bisaUbah' => $draft && ($user?->can('manage', $this->resource) ?? false),
            'bisaBatalkan' => $draft && ($user?->can('manage', $this->resource) ?? false),
            'bisaPosting' => $draft && ($user?->can('post', $this->resource) ?? false),
        ];
    }
}
