<?php

namespace App\Models;

use App\Enums\Persediaan\AksiDokumenStok;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockDocumentLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['stock_document_id', 'aksi', 'user_id', 'catatan'];

    protected $casts = ['aksi' => AksiDokumenStok::class];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
