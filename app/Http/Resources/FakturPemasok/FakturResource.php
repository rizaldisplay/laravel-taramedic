<?php

namespace App\Http\Resources\FakturPemasok;

use App\Enums\Pengadaan\StatusFaktur;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierInvoiceLog;
use App\Models\SupplierInvoicePayment;
use App\Models\SupplierPayment;
use App\Services\Pengadaan\FakturPemasokService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupplierInvoice */
class FakturResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(FakturPemasokService::RELASI);
        $user = $request->user();
        $milik = $user?->can('manage', $this->resource) ?? false;
        $draft = $this->status === StatusFaktur::Draft;
        $sisa = $this->status === StatusFaktur::Dibatalkan ? 0 : $this->sisaSen();
        $terbuka = $this->status->bisaDibayar();
        $diproses = $terbuka ? $this->alokasiDiproses->sum(fn ($a) => SupplierInvoice::sen($a->jumlah)) : 0;

        return [
            'id' => (string) $this->id,
            'nomor' => $this->nomor,
            'nomorFaktur' => $this->nomor_faktur,
            'penerimaan' => ['id' => (string) $this->goods_receipt_id, 'nomor' => $this->penerimaan?->nomor ?? ''],
            'pesanan' => $this->penerimaan?->pesanan?->nomor,
            'pemasok' => ['id' => (string) $this->supplier_id, 'kode' => $this->supplier?->kode ?? '', 'nama' => $this->supplier?->nama ?? ''],
            'gudang' => $this->gudang,
            'tanggalFaktur' => $this->tanggal_faktur?->format('Y-m-d'),
            'jatuhTempo' => $this->jatuh_tempo?->format('Y-m-d'),
            'lewatJatuhTempo' => $terbuka && $this->jatuh_tempo !== null && $this->jatuh_tempo->lt(today()),
            'subtotal' => (float) $this->subtotal,
            'diskon' => (float) $this->diskon,
            'ppn' => (float) $this->ppn,
            'total' => (float) $this->total,
            'dibayar' => (float) $this->dibayar,
            'sisa' => $sisa / 100,
            // Dicadangkan pembayaran yang sedang menunggu persetujuan; yang masih bisa dialokasikan = sisa - diproses.
            'diproses' => $diproses / 100,
            'catatan' => $this->catatan,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'jumlahItem' => $this->items->count(),
            'items' => $this->items->map(fn (SupplierInvoiceItem $i) => [
                'id' => (string) $i->id,
                'penerimaanItemId' => (string) $i->goods_receipt_item_id,
                'produkId' => (string) $i->drug_product_id,
                'kodeProduk' => $i->product?->kode_lokal ?? '',
                'namaProduk' => $i->product?->name ?? '',
                'satuan' => $i->satuan,
                'nomorBatch' => $i->nomor_batch,
                'jumlah' => $i->jumlah,
                'hargaSatuan' => (float) $i->harga_satuan,
            ])->values(),
            'pembayaran' => $this->payments->map(fn (SupplierInvoicePayment $p) => [
                'id' => (string) $p->id,
                'pembayaran' => $p->pembayaran ? ['id' => (string) $p->pembayaran->id, 'nomor' => $p->pembayaran->nomor] : null,
                'tanggalBayar' => $p->tanggal_bayar?->format('Y-m-d'),
                'jumlah' => (float) $p->jumlah,
                'metode' => $p->metode->value,
                'metodeLabel' => $p->metode->label(),
                'referensi' => $p->referensi,
                'catatan' => $p->catatan,
                'pencatat' => $p->user?->name ?? '-',
            ])->values(),
            'riwayat' => $this->logs->sortByDesc('id')->map(fn (SupplierInvoiceLog $l) => [
                'id' => (string) $l->id,
                'tipe' => $l->aksi->value,
                'judul' => $l->aksi->label(),
                'waktu' => $l->created_at?->toIso8601String(),
                'aktor' => $l->user?->name ?? 'Sistem',
                'catatan' => $l->catatan,
            ])->values(),
            'pembuat' => ['id' => (string) $this->created_by, 'nama' => $this->pembuat?->name ?? '-'],
            'dibuatPada' => $this->created_at?->toIso8601String(),
            'dipostingPada' => $this->diposting_at?->toIso8601String(),
            'dibatalkanPada' => $this->dibatalkan_at?->toIso8601String(),
            'alasanBatal' => $this->alasan_batal,
            'bisaUbah' => $milik && $draft,
            'bisaHapus' => $milik && $draft,
            'bisaPosting' => $draft && ($user?->can('post', $this->resource) ?? false),
            // Membuka menu Pembayaran dengan faktur ini terisi.
            'bisaBayar' => $terbuka && $sisa - $diproses > 0 && ($user?->can('create', SupplierPayment::class) ?? false),
            'bisaBatalkan' => $milik && $this->status === StatusFaktur::BelumDibayar && SupplierInvoice::sen($this->dibayar) === 0 && $diproses === 0,
        ];
    }
}
