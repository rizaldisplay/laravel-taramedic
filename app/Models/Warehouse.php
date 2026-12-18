<?php

namespace App\Models;

use App\Enums\Persediaan\TipeGudang;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Master gudang. `nama` adalah nilai yang disimpan di kolom `gudang` dokumen pengadaan & stock_ledger
 * (lihat KOLOM_GUDANG). Arsip = is_active false; hapus permanen hanya bila belum pernah dipakai.
 */
class Warehouse extends Model
{
    /** Tabel => kolom string yang merujuk nama gudang (ikut diganti saat gudang berganti nama). */
    public const KOLOM_GUDANG = [
        'procurement_requests' => ['gudang'],
        'purchase_orders' => ['gudang'],
        'goods_receipts' => ['gudang'],
        'stock_ledger' => ['gudang'],
        'supplier_returns' => ['gudang'],
        'supplier_invoices' => ['gudang'],
        'stock_lots' => ['gudang'],
        'stock_documents' => ['gudang', 'gudang_tujuan'],
    ];

    protected $fillable = ['kode', 'nama', 'tipe', 'lokasi', 'catatan', 'is_active', 'created_by', 'updated_by'];

    protected $casts = [
        'tipe' => TipeGudang::class,
        'is_active' => 'boolean',
    ];

    /** Kode, nama, lokasi (tidak peka huruf besar/kecil). */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(function (Builder $q) use ($like) {
            foreach (['nama', 'kode', 'lokasi'] as $kolom) {
                $q->orWhereRaw("LOWER({$kolom}) LIKE ?", [$like]);
            }
        });
    }

    /** Pencocokan nama tanpa peka huruf besar/kecil (sama di MySQL, PostgreSQL, SQLite). */
    public function scopeNama(Builder $query, string $nama): Builder
    {
        return $query->whereRaw('LOWER(nama) = ?', [mb_strtolower(trim($nama))]);
    }

    /** Nama gudang aktif, urut nama: pilihan gudang di form pengadaan. @return list<string> */
    public static function namaAktif(): array
    {
        return self::query()->where('is_active', true)->orderBy('nama')->pluck('nama')->all();
    }

    /** Ejaan resmi nama gudang (mis. "depo farmasi" -> "Depo Farmasi"); nilai asli bila tidak ada di master. */
    public static function namaKanonik(string $nama): string
    {
        $nama = trim($nama);

        return self::query()->nama($nama)->value('nama') ?? $nama;
    }
}
