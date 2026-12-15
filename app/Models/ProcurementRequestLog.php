<?php

namespace App\Models;

use App\Enums\Pengadaan\AksiPermintaan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProcurementRequestLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['procurement_request_id', 'aksi', 'user_id', 'catatan'];

    protected $casts = ['aksi' => AksiPermintaan::class];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
