<?php

namespace App\Models;

use App\Enums\Persediaan\JenisTransaksiStok;
use App\Enums\Persediaan\StatusDokumenStok;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Dokumen transaksi stok (Persediaan > Transaksi Stok). Draft dapat dihapus; yang diposting tidak berubah. */
class StockDocument extends Model
{
    protected $fillable = [
        'nomor', 'jenis', 'area', 'gudang', 'gudang_tujuan', 'tanggal', 'catatan', 'status', 'approval_request_id',
        'diajukan_at', 'diposting_at', 'diposting_by', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'jenis' => JenisTransaksiStok::class,
        'status' => StatusDokumenStok::class,
        'tanggal' => 'date',
        'diajukan_at' => 'datetime',
        'diposting_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(StockDocumentItem::class)->orderBy('id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(StockDocumentLog::class)->orderByDesc('id');
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class, 'approval_request_id');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function pemosting(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diposting_by');
    }

    /** Nomor dokumen, gudang, atau produk/batch di barisnya (tidak peka huruf). */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(fn (Builder $q) => $q->whereRaw('LOWER(nomor) LIKE ?', [$like])
            ->orWhereRaw('LOWER(gudang) LIKE ?', [$like])
            ->orWhereHas('items', fn ($i) => $i->whereRaw('LOWER(nomor_batch) LIKE ?', [$like])
                ->orWhereHas('product', fn ($p) => $p->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(kode_lokal) LIKE ?', [$like]))));
    }
}
