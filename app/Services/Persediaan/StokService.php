<?php

namespace App\Services\Persediaan;

use App\Enums\Pengadaan\StatusRetur;
use App\Enums\Persediaan\StatusDokumenStok;
use App\Enums\Persediaan\StatusReservasi;
use App\Models\StockLedger;
use App\Models\StockReservation;
use App\Models\SupplierReturnItem;
use Illuminate\Support\Facades\DB;

/**
 * Saldo persediaan dari stock_ledger (per gudang + produk + satuan + batch).
 *
 * Retur pemasok yang menunggu persetujuan MENCADANGKAN stok: stok baru dikurangi saat disetujui
 * (event keputusan dikirim setelah transaksi persetujuan selesai, jadi pengurangan tidak boleh gagal).
 * Reservasi stok aktif (Persediaan > Saldo & Batch) dan dokumen Transaksi Stok yang menunggu persetujuan juga
 * mencadangkan stok.
 * Modul lain yang mengeluarkan stok (resep, mutasi, pemusnahan) wajib memakai tersedia(), bukan saldo().
 */
final class StokService
{
    public function saldo(string $gudang, int $produkId, string $satuan, string $batch): int
    {
        return (int) StockLedger::query()
            ->where('gudang', $gudang)->where('drug_product_id', $produkId)
            ->where('satuan', $satuan)->where('nomor_batch', $batch)
            ->sum('jumlah');
    }

    /** Jumlah yang dicadangkan: retur pemasok menunggu persetujuan + reservasi stok aktif + dokumen stok menunggu. */
    public function dicadangkan(string $gudang, int $produkId, string $satuan, string $batch, ?int $kecualiReturId = null): int
    {
        return $this->dicadangkanRetur($gudang, $produkId, $satuan, $batch, $kecualiReturId)
            + $this->ditahanReservasi($gudang, $produkId, $satuan, $batch)
            + $this->dicadangkanDokumen($gudang, $produkId, $satuan, $batch);
    }

    /**
     * Pengurangan dari dokumen Transaksi Stok yang menunggu persetujuan: pemusnahan (jumlah positif) serta koreksi /
     * opname dengan jumlah negatif. Dicadangkan sejak diajukan agar penerapan setelah disetujui tidak membuat saldo minus.
     */
    public function dicadangkanDokumen(string $gudang, int $produkId, string $satuan, string $batch, ?int $kecualiDokumenId = null): int
    {
        return (int) DB::table('stock_document_items as i')->join('stock_documents as d', 'd.id', '=', 'i.stock_document_id')
            ->where('d.gudang', $gudang)->where('d.status', StatusDokumenStok::MenungguPersetujuan->value)
            ->where('i.drug_product_id', $produkId)->where('i.satuan', $satuan)->where('i.nomor_batch', $batch)
            ->when($kecualiDokumenId, fn ($q, $id) => $q->where('d.id', '<>', $id))
            ->selectRaw("COALESCE(SUM(CASE WHEN d.jenis = 'pemusnahan' THEN i.jumlah WHEN i.jumlah < 0 THEN -i.jumlah ELSE 0 END), 0) as total")
            ->value('total');
    }

    /** Jumlah yang ditahan reservasi stok aktif pada lot ini. */
    public function ditahanReservasi(string $gudang, int $produkId, string $satuan, string $batch): int
    {
        return (int) StockReservation::query()->where('status', StatusReservasi::Aktif->value)
            ->whereHas('lot', fn ($q) => $q->where('gudang', $gudang)->where('drug_product_id', $produkId)
                ->where('satuan', $satuan)->where('nomor_batch', $batch))
            ->sum('jumlah');
    }

    /** Jumlah yang dicadangkan retur pemasok berstatus menunggu persetujuan. */
    public function dicadangkanRetur(string $gudang, int $produkId, string $satuan, string $batch, ?int $kecualiReturId = null): int
    {
        return (int) SupplierReturnItem::query()
            ->where('drug_product_id', $produkId)->where('satuan', $satuan)->where('nomor_batch', $batch)
            ->whereHas('retur', fn ($q) => $q->where('gudang', $gudang)
                ->where('status', StatusRetur::MenungguPersetujuan->value)
                ->when($kecualiReturId, fn ($q, $id) => $q->whereKeyNot($id)))
            ->sum('jumlah');
    }

    public function tersedia(string $gudang, int $produkId, string $satuan, string $batch, ?int $kecualiReturId = null): int
    {
        return max(0, $this->saldo($gudang, $produkId, $satuan, $batch) - $this->dicadangkan($gudang, $produkId, $satuan, $batch, $kecualiReturId));
    }
}
