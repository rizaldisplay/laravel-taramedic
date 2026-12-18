<?php

namespace App\Models;

use App\Enums\Pengadaan\AksiRetur;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierReturnLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['supplier_return_id', 'aksi', 'user_id', 'catatan'];

    protected $casts = ['aksi' => AksiRetur::class];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
