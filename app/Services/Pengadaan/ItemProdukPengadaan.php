<?php

namespace App\Services\Pengadaan;

use App\Models\DrugProduct;
use Illuminate\Validation\ValidationException;

/**
 * Validasi baris item dokumen pengadaan (Permintaan Pengadaan, Pesanan Pembelian):
 * produk harus aktif di Master Farmasi, satuan = satuan dasar/kemasan aktif produk (penulisan baku),
 * dan pasangan (produk, satuan) tidak boleh ganda dalam satu dokumen.
 */
final class ItemProdukPengadaan
{
    public function __construct(private readonly MappingProdukPemasokService $mapping) {}

    /**
     * @template T of array{drug_product_id: int, satuan: string}
     *
     * @param  list<T>  $items
     * @return list<T> baris yang sama dengan `satuan` baku
     */
    public function baku(array $items): array
    {
        $produk = DrugProduct::query()->with(['packagings' => fn ($q) => $q->where('is_active', true)])
            ->whereIn('id', array_column($items, 'drug_product_id'))->get()->keyBy('id');
        $hasil = [];
        $kunci = [];

        foreach (array_values($items) as $i => $item) {
            $p = $produk[$item['drug_product_id']] ?? null;
            if ($p === null || ! $p->is_active) {
                throw ValidationException::withMessages(["items.{$i}.produkId" => 'Produk tidak ditemukan atau nonaktif di Master Produk.']);
            }
            $satuan = $this->mapping->satuanProduk($p);
            $cocok = collect($satuan)->first(fn ($s) => mb_strtolower($s) === mb_strtolower(trim($item['satuan'])));
            if ($satuan !== [] && $cocok === null) {
                throw ValidationException::withMessages(["items.{$i}.satuan" => 'Satuan harus salah satu dari: '.implode(', ', $satuan).'.']);
            }
            $baku = $cocok ?? trim($item['satuan']);
            $k = $p->id.'|'.mb_strtolower($baku);
            if (isset($kunci[$k])) {
                throw ValidationException::withMessages(["items.{$i}.produkId" => "{$p->name} ({$baku}) sudah ada di daftar item."]);
            }
            $kunci[$k] = true;
            $hasil[] = [...$item, 'drug_product_id' => $p->id, 'satuan' => $baku];
        }

        return $hasil;
    }
}
