<?php

namespace App\Events;

use App\Enums\Approval\Keputusan;
use App\Models\ApprovalRequest;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pengajuan selesai (disetujui/ditolak) atau dikembalikan untuk revisi.
 * Modul sumber mendengarkan event ini untuk menindaklanjuti dokumennya
 * (cek `$request->jenis_dokumen` dan `$request->subject`).
 */
class ApprovalRequestDecided
{
    use Dispatchable;

    public function __construct(public ApprovalRequest $request, public Keputusan $keputusan) {}
}
