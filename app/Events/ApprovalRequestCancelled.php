<?php

namespace App\Events;

use App\Models\ApprovalRequest;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pengajuan ditarik pengaju (status dibatalkan).
 * Modul sumber mendengarkan event ini untuk menyelaraskan status dokumennya.
 */
class ApprovalRequestCancelled
{
    use Dispatchable;

    public function __construct(public ApprovalRequest $request) {}
}
