<?php

namespace App\Models;

use App\Enums\Approval\StepStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalRequestStep extends Model
{
    protected $fillable = ['approval_request_id', 'urutan', 'nama_tahap', 'status', 'decided_by', 'decided_at', 'catatan'];

    protected $casts = [
        'status' => StepStatus::class,
        'urutan' => 'integer',
        'decided_at' => 'datetime',
    ];

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
