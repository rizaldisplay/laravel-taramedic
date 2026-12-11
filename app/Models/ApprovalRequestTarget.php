<?php

namespace App\Models;

use App\Enums\Approval\TargetType;
use Illuminate\Database\Eloquent\Model;

class ApprovalRequestTarget extends Model
{
    public $timestamps = false;

    protected $fillable = ['approval_request_id', 'urutan', 'target_type', 'target_value'];

    protected $casts = [
        'target_type' => TargetType::class,
        'urutan' => 'integer',
    ];
}
