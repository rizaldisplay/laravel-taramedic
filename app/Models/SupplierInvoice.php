<?php

namespace App\Models;

use App\Enums\Pengadaan\StatusFaktur;
use App\Enums\Pengadaan\StatusPembayaran;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Faktur (tagihan) pemasok atas satu penerimaan barang yang sudah diposting. */
class SupplierInvoice extends Model
{
    protected $fillable = [
        'nomor', 'nomor_faktur', 'goods_receipt_id', 'supplier_id', 'gudang', 'tanggal_faktur', 'jatuh_tempo',
        'subtotal', 'diskon', 'ppn', 'total', 'dibayar', 'catatan', 'status',
        'diposting_at', 'diposting_by', 'dibatalkan_at', 'alasan_batal', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'status' => StatusFaktur::class,
        'tanggal_faktur' => 'date',
        'jatuh_tempo' => 'date',
        'subtotal' => 'decimal:2',
        'diskon' => 'decimal:2',
        'ppn' => 'decimal:2',
        'total' => 'decimal:2',
        'dibayar' => 'decimal:2',
        'diposting_at' => 'datetime',
        'dibatalkan_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierInvoicePayment::class)->orderBy('id');
    }

    /** Alokasi dari pembayaran yang sedang diajukan (nominalnya dicadangkan dari sisa tagihan). */
    public function alokasiDiproses(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class)
            ->whereHas('pembayaran', fn ($q) => $q->where('status', StatusPembayaran::MenungguPersetujuan->value));
    }

    public function logs(): HasMany
    {
        return $this->hasMany(SupplierInvoiceLog::class)->orderBy('id');
    }

    public function penerimaan(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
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

    /** Sisa tagihan dalam sen (hindari pembulatan float). */
    public function sisaSen(): int
    {
        return max(0, self::sen($this->total) - self::sen($this->dibayar));
    }

    public static function sen(mixed $nilai): int
    {
        return (int) round(((float) $nilai) * 100);
    }

    /** Cari di nomor internal, nomor faktur pemasok, nomor GR, gudang, dan nama/kode pemasok. */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(fn (Builder $q) => $q->whereRaw('LOWER(nomor) LIKE ?', [$like])
            ->orWhereRaw('LOWER(nomor_faktur) LIKE ?', [$like])
            ->orWhereRaw('LOWER(gudang) LIKE ?', [$like])
            ->orWhereHas('penerimaan', fn (Builder $g) => $g->whereRaw('LOWER(nomor) LIKE ?', [$like]))
            ->orWhereHas('supplier', fn (Builder $s) => $s->whereRaw('LOWER(nama) LIKE ?', [$like])
                ->orWhereRaw('LOWER(kode) LIKE ?', [$like])));
    }
}
