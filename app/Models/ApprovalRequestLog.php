<?php

namespace App\Models;

use App\Enums\Approval\LogAksi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalRequestLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['approval_request_id', 'urutan', 'nama_tahap', 'aksi', 'user_id', 'catatan'];

    protected $casts = [
        'aksi' => LogAksi::class,
        'urutan' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
