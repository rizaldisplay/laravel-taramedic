<?php

namespace App\Events;

use App\Models\ApprovalRequest;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pengajuan yang dikembalikan diajukan ulang (status kembali menunggu).
 * Modul sumber mendengarkan event ini untuk menyelaraskan status dokumennya.
 */
class ApprovalRequestResubmitted
{
    use Dispatchable;

    public function __construct(public ApprovalRequest $request) {}
}
