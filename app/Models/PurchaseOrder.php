<?php

namespace App\Models;

use App\Enums\Pengadaan\StatusPenerimaan;
use App\Enums\Pengadaan\StatusPesanan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pesanan Pembelian (PO) ke pemasok; disetujui lewat Pusat Persetujuan (jenis purchase_order). */
class PurchaseOrder extends Model
{
    protected $fillable = [
        'nomor', 'supplier_id', 'procurement_request_id', 'gudang', 'tanggal_diharapkan', 'catatan',
        'subtotal', 'diskon', 'ppn', 'total', 'status', 'approval_request_id',
        'diajukan_at', 'diputuskan_at', 'ditutup_at', 'alasan_tutup', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'status' => StatusPesanan::class,
        'tanggal_diharapkan' => 'date',
        'subtotal' => 'decimal:2',
        'diskon' => 'decimal:2',
        'ppn' => 'decimal:2',
        'total' => 'decimal:2',
        'diajukan_at' => 'datetime',
        'diputuskan_at' => 'datetime',
        'ditutup_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class)->orderBy('id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(PurchaseOrderLog::class)->orderBy('id');
    }

    /** Penerimaan barang yang sudah diposting (Riwayat Penerimaan PO). */
    public function penerimaanDiposting(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class)->where('status', StatusPenerimaan::Diposting->value)
            ->orderBy('diposting_at')->orderBy('id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function permintaan(): BelongsTo
    {
        return $this->belongsTo(ProcurementRequest::class, 'procurement_request_id');
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class, 'approval_request_id');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Cari di nomor PO, gudang, dan nama/kode pemasok. */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(fn (Builder $q) => $q->whereRaw('LOWER(nomor) LIKE ?', [$like])
            ->orWhereRaw('LOWER(gudang) LIKE ?', [$like])
            ->orWhereHas('supplier', fn (Builder $s) => $s->whereRaw('LOWER(nama) LIKE ?', [$like])
                ->orWhereRaw('LOWER(kode) LIKE ?', [$like])));
    }
}
