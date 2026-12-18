<?php

namespace App\Models;

use App\Enums\Pengadaan\MetodeBayarPemasok;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pembayaran yang sudah diterapkan ke faktur (hanya-tambah), dari dokumen pembayaran yang disetujui. */
class SupplierInvoicePayment extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['supplier_invoice_id', 'supplier_payment_id', 'tanggal_bayar', 'jumlah', 'metode', 'referensi', 'catatan', 'user_id'];

    protected $casts = [
        'tanggal_bayar' => 'date',
        'jumlah' => 'decimal:2',
        'metode' => MetodeBayarPemasok::class,
    ];

    public function pembayaran(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
