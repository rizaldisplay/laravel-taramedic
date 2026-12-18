<?php

namespace App\Http\Resources\PesananPembelian;

use App\Enums\Pengadaan\StatusPesanan;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseOrderLog;
use App\Services\Pengadaan\MappingProdukPemasokService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PurchaseOrder */
class PesananResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['items.product:id,kode_lokal,name,satuan_dasar', 'items.product.packagings', 'logs.user:id,name',
            'supplier:id,kode,nama,tempo_hari', 'pembuat:id,name', 'approval:id,nomor,status,tahap_aktif', 'permintaan:id,nomor',
            'penerimaanDiposting.items.product:id,name']);
        $user = $request->user();
        $milik = $user?->can('manage', $this->resource) ?? false;
        $draf = $this->status === StatusPesanan::Draft;

        return [
            'id' => (string) $this->id,
            'nomor' => $this->nomor,
            'pemasok' => ['id' => (string) $this->supplier_id, 'kode' => $this->supplier?->kode ?? '', 'nama' => $this->supplier?->nama ?? '',
                'tempoHari' => $this->supplier?->tempo_hari],
            'permintaan' => $this->permintaan ? ['id' => (string) $this->permintaan->id, 'nomor' => $this->permintaan->nomor] : null,
            'gudang' => $this->gudang,
            'tanggalDiharapkan' => $this->tanggal_diharapkan?->format('Y-m-d'),
            'catatan' => $this->catatan,
            'subtotal' => (float) $this->subtotal,
            'diskon' => (float) $this->diskon,
            'ppn' => (float) $this->ppn,
            'total' => (float) $this->total,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'jumlahBaris' => $this->items->count(),
            'items' => $this->items->map(fn (PurchaseOrderItem $i) => [
                'id' => (string) $i->id,
                'produkId' => (string) $i->drug_product_id,
                'kodeProduk' => $i->product?->kode_lokal ?? '',
                'namaProduk' => $i->product?->name ?? '',
                'satuan' => $i->satuan,
                'satuanOpsi' => $draf && $i->product ? app(MappingProdukPemasokService::class)->satuanProduk($i->product) : [],
                'hargaSatuan' => (float) $i->harga_satuan,
                'dipesan' => $i->jumlah_dipesan,
                'diterima' => $i->jumlah_diterima,
            ])->values(),
            // Penerimaan barang yang sudah diposting, terlama lebih dulu.
            'riwayatPenerimaan' => $this->penerimaanDiposting->map(fn (GoodsReceipt $gr) => [
                'id' => (string) $gr->id,
                'nomorGr' => $gr->nomor,
                'statusLabel' => $gr->status->label(),
                'waktu' => $gr->diposting_at?->toIso8601String(),
                'ringkasan' => mb_substr($gr->items->map(fn (GoodsReceiptItem $i) => ($i->product?->name ?? 'Produk')." {$i->jumlah} {$i->satuan} (batch {$i->nomor_batch})")->implode(', '), 0, 500),
            ])->values(),
            'riwayat' => $this->logs->sortByDesc('id')->map(fn (PurchaseOrderLog $l) => [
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
            'ditutupPada' => $this->ditutup_at?->toIso8601String(),
            'alasanTutup' => $this->alasan_tutup,
            'persetujuan' => $this->approval ? [
                'id' => (string) $this->approval->id,
                'nomor' => $this->approval->nomor,
                'status' => $this->approval->status->value,
                'statusLabel' => $this->approval->status->label(),
                'tahapAktif' => $this->approval->tahap_aktif,
            ] : null,
            'bisaUbah' => $milik && $draf,
            'bisaAjukan' => $milik && $draf,
            'bisaHapus' => $milik && $draf,
            'bisaTarik' => $milik && $this->status === StatusPesanan::Diajukan,
            'bisaTutup' => ($user?->can('close', $this->resource) ?? false) && $this->status->bisaDitutup(),
            // Tombol "Catat penerimaan" (membuka /penerimaan?po=ID).
            'bisaTerima' => ($user?->can('create', GoodsReceipt::class) ?? false) && $this->status->bisaDiterima(),
        ];
    }
}
