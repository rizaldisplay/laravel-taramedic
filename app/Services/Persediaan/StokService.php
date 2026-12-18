<?php

namespace App\Services\Persediaan;

use App\Enums\Pengadaan\StatusRetur;
use App\Models\StockLedger;
use App\Models\SupplierReturnItem;

/**
 * Saldo persediaan dari stock_ledger (per gudang + produk + satuan + batch).
 *
 * Retur pemasok yang menunggu persetujuan MENCADANGKAN stok: stok baru dikurangi saat disetujui
 * (event keputusan dikirim setelah transaksi persetujuan selesai, jadi pengurangan tidak boleh gagal).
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

    /** Jumlah yang dicadangkan retur pemasok berstatus menunggu persetujuan. */
    public function dicadangkan(string $gudang, int $produkId, string $satuan, string $batch, ?int $kecualiReturId = null): int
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
