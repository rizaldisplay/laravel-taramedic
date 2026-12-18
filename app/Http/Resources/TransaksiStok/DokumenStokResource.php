<?php

namespace App\Http\Resources\TransaksiStok;

use App\Enums\Persediaan\StatusDokumenStok;
use App\Models\StockDocument;
use App\Models\StockDocumentItem;
use App\Models\StockDocumentLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockDocument */
class DokumenStokResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['items.product:id,kode_lokal,name,kelas', 'logs.user:id,name', 'pembuat:id,name', 'pemosting:id,name',
            'approval:id,nomor,status,tahap_aktif']);
        $milik = $request->user()?->can('manage', $this->resource) ?? false;
        $draft = $this->status === StatusDokumenStok::Draft;
        $butuhPersetujuan = $this->jenis->jenisPersetujuan() !== null;

        return [
            'id' => (string) $this->id,
            'nomor' => $this->nomor,
            'jenis' => $this->jenis->value,
            'jenisLabel' => $this->jenis->label(),
            'butuhPersetujuan' => $butuhPersetujuan,
            'area' => $this->area,
            'gudang' => $this->gudang,
            'gudangTujuan' => $this->gudang_tujuan,
            'tanggal' => $this->tanggal?->format('Y-m-d'),
            'catatan' => $this->catatan,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'jumlahBaris' => $this->items->count(),
            'items' => $this->items->map(fn (StockDocumentItem $i) => [
                'id' => (string) $i->id,
                'produk' => ['id' => (string) $i->drug_product_id, 'kode' => $i->product?->kode_lokal ?? '', 'nama' => $i->product?->name ?? '', 'kelas' => $i->product?->kelas ?? ''],
                'satuan' => $i->satuan,
                'nomorBatch' => $i->nomor_batch,
                'tanggalKedaluwarsa' => $i->tanggal_kedaluwarsa?->format('Y-m-d'),
                'jumlah' => $i->jumlah,
                'stokFisik' => $i->stok_fisik,
                'stokSistem' => $i->stok_sistem,
                'hargaSatuan' => $i->harga_satuan !== null ? (float) $i->harga_satuan : null,
                'alasan' => $i->alasan,
            ])->values(),
            'riwayat' => $this->logs->sortByDesc('id')->map(fn (StockDocumentLog $l) => [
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
            'dipostingPada' => $this->diposting_at?->toIso8601String(),
            'pemosting' => $this->pemosting?->name,
            'persetujuan' => $this->approval ? [
                'id' => (string) $this->approval->id,
                'nomor' => $this->approval->nomor,
                'status' => $this->approval->status->value,
                'statusLabel' => $this->approval->status->label(),
                'tahapAktif' => $this->approval->tahap_aktif,
            ] : null,
            'bisaUbah' => $milik && $draft,
            'bisaProses' => $milik && $draft,
            'bisaHapus' => $milik && $draft,
            'bisaTarik' => $milik && $this->status === StatusDokumenStok::MenungguPersetujuan,
        ];
    }
}
