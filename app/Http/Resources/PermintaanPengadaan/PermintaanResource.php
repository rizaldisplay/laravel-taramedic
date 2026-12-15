<?php

namespace App\Http\Resources\PermintaanPengadaan;

use App\Enums\Pengadaan\StatusPermintaan;
use App\Models\ProcurementRequest;
use App\Models\ProcurementRequestItem;
use App\Models\ProcurementRequestLog;
use App\Services\Pengadaan\MappingProdukPemasokService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ProcurementRequest */
class PermintaanResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['items.product:id,kode_lokal,name,satuan_dasar', 'items.product.packagings', 'logs.user:id,name', 'supplier:id,nama', 'pembuat:id,name', 'approval:id,nomor,status,tahap_aktif', 'purchaseOrders:id,procurement_request_id,nomor,status']);
        $po = $this->purchaseOrders->sortByDesc('id')->first();
        $milik = $request->user()?->can('manage', $this->resource) ?? false;
        $draf = $this->status === StatusPermintaan::Draft;

        return [
            'id' => (string) $this->id,
            'nomor' => $this->nomor,
            'gudang' => $this->gudang,
            'dibutuhkanUntuk' => $this->dibutuhkan_untuk,
            'prioritas' => $this->prioritas->value,
            'prioritasLabel' => $this->prioritas->label(),
            'dibutuhkanPada' => $this->dibutuhkan_pada?->format('Y-m-d'),
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'catatan' => $this->catatan,
            'pemasok' => $this->supplier ? ['id' => (string) $this->supplier->id, 'nama' => $this->supplier->nama] : null,
            'jumlahItem' => $this->items->count(),
            'items' => $this->items->map(fn (ProcurementRequestItem $i) => [
                'id' => (string) $i->id,
                'produkId' => (string) $i->drug_product_id,
                'kodeProduk' => $i->product?->kode_lokal ?? '',
                'namaItem' => $i->product?->name ?? '',
                'satuan' => $i->satuan,
                // Pilihan satuan untuk form ubah draf (satuan dasar + kemasan aktif produk).
                'satuanOpsi' => $draf && $i->product ? app(MappingProdukPemasokService::class)->satuanProduk($i->product) : [],
                'diminta' => $i->jumlah_diminta,
                'diterima' => $i->jumlah_diterima,
                'dialokasikan' => $i->jumlah_dialokasikan,
            ])->values(),
            'riwayat' => $this->logs->sortByDesc('id')->map(fn (ProcurementRequestLog $l) => [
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
            // PO terbaru yang dibuat dari permintaan ini (termasuk yang ditolak).
            'pesanan' => $po ? ['id' => (string) $po->id, 'nomor' => $po->nomor, 'status' => $po->status->value, 'statusLabel' => $po->status->label()] : null,
            'bisaUbah' => $milik && $draf,
            'bisaAjukan' => $milik && $draf,
            'bisaHapus' => $milik && $draf,
            'bisaTarik' => $milik && $this->status === StatusPermintaan::MenungguTinjauan,
        ];
    }
}
