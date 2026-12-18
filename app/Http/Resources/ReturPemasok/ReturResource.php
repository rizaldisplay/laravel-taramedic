<?php

namespace App\Http\Resources\ReturPemasok;

use App\Enums\Pengadaan\StatusRetur;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\SupplierReturnLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupplierReturn */
class ReturResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['items.product:id,kode_lokal,name', 'logs.user:id,name', 'penerimaan:id,nomor',
            'supplier:id,kode,nama', 'pembuat:id,name', 'approval:id,nomor,status,tahap_aktif']);
        $milik = $request->user()?->can('manage', $this->resource) ?? false;
        $draft = $this->status === StatusRetur::Draft;

        return [
            'id' => (string) $this->id,
            'nomor' => $this->nomor,
            'penerimaan' => ['id' => (string) $this->goods_receipt_id, 'nomor' => $this->penerimaan?->nomor ?? ''],
            'pemasok' => ['id' => (string) $this->supplier_id, 'kode' => $this->supplier?->kode ?? '', 'nama' => $this->supplier?->nama ?? ''],
            'gudang' => $this->gudang,
            'catatan' => $this->catatan,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'jumlahItem' => $this->items->count(),
            'items' => $this->items->map(fn (SupplierReturnItem $i) => [
                'id' => (string) $i->id,
                'penerimaanItemId' => (string) $i->goods_receipt_item_id,
                'produkId' => (string) $i->drug_product_id,
                'kodeProduk' => $i->product?->kode_lokal ?? '',
                'namaProduk' => $i->product?->name ?? '',
                'satuan' => $i->satuan,
                'nomorBatch' => $i->nomor_batch,
                'tanggalKedaluwarsa' => $i->tanggal_kedaluwarsa?->format('Y-m-d'),
                'jumlah' => $i->jumlah,
                'alasan' => $i->alasan,
            ])->values(),
            'riwayat' => $this->logs->sortByDesc('id')->map(fn (SupplierReturnLog $l) => [
                'id' => (string) $l->id,
                'tipe' => $l->aksi->value,
                'judul' => $l->aksi->label(),
                'waktu' => $l->created_at?->toIso8601String(),
                'aktor' => $l->user?->name ?? 'Sistem',
                'catatan' => $l->catatan,
            ])->values(),
            'pembuat' => ['id' => (string) $this->created_by, 'nama' => $this->pembuat?->name ?? '-'],
            'dibuatPada' => $this->created_at?->toIso8601String(),
            'diajukanPada' => $this->diajukan_at?->toIso8601String(),
            'diputuskanPada' => $this->diputuskan_at?->toIso8601String(),
            'persetujuan' => $this->approval ? [
                'id' => (string) $this->approval->id,
                'nomor' => $this->approval->nomor,
                'status' => $this->approval->status->value,
                'statusLabel' => $this->approval->status->label(),
                'tahapAktif' => $this->approval->tahap_aktif,
            ] : null,
            'bisaUbah' => $milik && $draft,
            'bisaAjukan' => $milik && $draft,
            'bisaHapus' => $milik && $draft,
            'bisaTarik' => $milik && $this->status === StatusRetur::MenungguPersetujuan,
        ];
    }
}
