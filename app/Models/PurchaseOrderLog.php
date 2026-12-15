<?php

namespace App\Models;

use App\Enums\Pengadaan\AksiPesanan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['purchase_order_id', 'aksi', 'user_id', 'catatan'];

    protected $casts = ['aksi' => AksiPesanan::class];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
