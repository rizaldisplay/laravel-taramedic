<?php

namespace App\Models;

use App\Enums\Pengadaan\AksiPembayaran;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPaymentLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['supplier_payment_id', 'aksi', 'user_id', 'catatan'];

    protected $casts = ['aksi' => AksiPembayaran::class];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
