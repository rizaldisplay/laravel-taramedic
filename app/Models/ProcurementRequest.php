<?php

namespace App\Models;

use App\Enums\Pengadaan\PrioritasPermintaan;
use App\Enums\Pengadaan\StatusPermintaan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Permintaan Pengadaan: kebutuhan barang klinik yang ditinjau lewat Pusat Persetujuan sebelum dibuat PO. */
class ProcurementRequest extends Model
{
    protected $fillable = [
        'nomor', 'gudang', 'dibutuhkan_untuk', 'prioritas', 'dibutuhkan_pada', 'supplier_id', 'catatan', 'status',
        'approval_request_id', 'diajukan_at', 'diputuskan_at', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'prioritas' => PrioritasPermintaan::class,
        'status' => StatusPermintaan::class,
        'dibutuhkan_pada' => 'date',
        'diajukan_at' => 'datetime',
        'diputuskan_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(ProcurementRequestItem::class)->orderBy('id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ProcurementRequestLog::class)->orderBy('id');
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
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

    /** Cari di nomor, gudang, keperluan, dan nama/kode produk. */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(fn (Builder $q) => $q->whereRaw('LOWER(nomor) LIKE ?', [$like])
            ->orWhereRaw('LOWER(gudang) LIKE ?', [$like])
            ->orWhereRaw('LOWER(dibutuhkan_untuk) LIKE ?', [$like])
            ->orWhereHas('items.product', fn (Builder $p) => $p->whereRaw('LOWER(name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(kode_lokal) LIKE ?', [$like])));
    }
}
