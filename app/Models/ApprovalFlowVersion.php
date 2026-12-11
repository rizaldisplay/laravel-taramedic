<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Salinan alur saat diterbitkan; tidak pernah diubah setelah dibuat. */
class ApprovalFlowVersion extends Model
{
    public $timestamps = false;

    protected $fillable = ['approval_flow_id', 'versi', 'nama', 'jenis_dokumen', 'tahapan', 'published_by', 'published_at'];

    protected $casts = [
        'jenis_dokumen' => 'array',
        'tahapan' => 'array',
        'versi' => 'integer',
        'published_at' => 'datetime',
    ];

    public function flow(): BelongsTo
    {
        return $this->belongsTo(ApprovalFlow::class, 'approval_flow_id');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
