<?php

namespace App\Models;

use App\Enums\Pengadaan\AksiFaktur;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierInvoiceLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['supplier_invoice_id', 'aksi', 'user_id', 'catatan'];

    protected $casts = ['aksi' => AksiFaktur::class];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
