<?php

namespace App\Models;

use App\Enums\Pengadaan\StatusRetur;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Retur barang ke pemasok dari satu penerimaan; disetujui lewat Pusat Persetujuan (jenis retur_pemasok). */
class SupplierReturn extends Model
{
    protected $fillable = [
        'nomor', 'goods_receipt_id', 'supplier_id', 'gudang', 'catatan', 'status', 'approval_request_id',
        'diajukan_at', 'diputuskan_at', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'status' => StatusRetur::class,
        'diajukan_at' => 'datetime',
        'diputuskan_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(SupplierReturnItem::class)->orderBy('id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(SupplierReturnLog::class)->orderBy('id');
    }

    public function penerimaan(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class, 'approval_request_id');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Cari di nomor retur, nomor GR, gudang, dan nama/kode pemasok. */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(fn (Builder $q) => $q->whereRaw('LOWER(nomor) LIKE ?', [$like])
            ->orWhereRaw('LOWER(gudang) LIKE ?', [$like])
            ->orWhereHas('penerimaan', fn (Builder $g) => $g->whereRaw('LOWER(nomor) LIKE ?', [$like]))
            ->orWhereHas('supplier', fn (Builder $s) => $s->whereRaw('LOWER(nama) LIKE ?', [$like])
                ->orWhereRaw('LOWER(kode) LIKE ?', [$like])));
    }
}
