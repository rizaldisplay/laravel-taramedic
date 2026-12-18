<?php

namespace App\Models;

use App\Enums\Pengadaan\StatusPenerimaan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Penerimaan barang (GR) dari PO atau pembelian langsung; stok bertambah saat diposting. */
class GoodsReceipt extends Model
{
    protected $fillable = [
        'nomor', 'purchase_order_id', 'supplier_id', 'gudang', 'tanggal_terima', 'nomor_surat_jalan', 'catatan',
        'status', 'diposting_at', 'diposting_by', 'dibatalkan_at', 'alasan_batal', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'status' => StatusPenerimaan::class,
        'tanggal_terima' => 'date',
        'diposting_at' => 'datetime',
        'dibatalkan_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(GoodsReceiptItem::class)->orderBy('id');
    }

    public function pesanan(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function pemosting(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diposting_by');
    }

    /** Cari di nomor GR, nomor surat jalan, gudang, nomor PO, dan nama/kode pemasok. */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(fn (Builder $q) => $q->whereRaw('LOWER(nomor) LIKE ?', [$like])
            ->orWhereRaw('LOWER(nomor_surat_jalan) LIKE ?', [$like])
            ->orWhereRaw('LOWER(gudang) LIKE ?', [$like])
            ->orWhereHas('pesanan', fn (Builder $p) => $p->whereRaw('LOWER(nomor) LIKE ?', [$like]))
            ->orWhereHas('supplier', fn (Builder $s) => $s->whereRaw('LOWER(nama) LIKE ?', [$like])
                ->orWhereRaw('LOWER(kode) LIKE ?', [$like])));
    }
}
