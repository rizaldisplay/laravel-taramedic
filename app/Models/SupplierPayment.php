<?php

namespace App\Models;

use App\Enums\Pengadaan\MetodeBayarPemasok;
use App\Enums\Pengadaan\StatusPembayaran;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Keputusan pembayaran ke satu pemasok, dialokasikan ke faktur; disetujui lewat Pusat Persetujuan (pembayaran_pemasok). */
class SupplierPayment extends Model
{
    protected $fillable = [
        'nomor', 'supplier_id', 'tanggal_bayar', 'metode', 'referensi', 'catatan', 'total', 'status', 'approval_request_id',
        'diajukan_at', 'diputuskan_at', 'dibatalkan_at', 'alasan_batal', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'status' => StatusPembayaran::class,
        'metode' => MetodeBayarPemasok::class,
        'tanggal_bayar' => 'date',
        'total' => 'decimal:2',
        'diajukan_at' => 'datetime',
        'diputuskan_at' => 'datetime',
        'dibatalkan_at' => 'datetime',
    ];

    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class)->orderBy('id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(SupplierPaymentLog::class)->orderBy('id');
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

    /** Cari di nomor pembayaran, referensi, nama/kode pemasok, dan nomor faktur yang dialokasikan. */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(fn (Builder $q) => $q->whereRaw('LOWER(nomor) LIKE ?', [$like])
            ->orWhereRaw('LOWER(referensi) LIKE ?', [$like])
            ->orWhereHas('supplier', fn (Builder $s) => $s->whereRaw('LOWER(nama) LIKE ?', [$like])
                ->orWhereRaw('LOWER(kode) LIKE ?', [$like]))
            ->orWhereHas('allocations.faktur', fn (Builder $f) => $f->whereRaw('LOWER(nomor_faktur) LIKE ?', [$like])
                ->orWhereRaw('LOWER(nomor) LIKE ?', [$like])));
    }
}
