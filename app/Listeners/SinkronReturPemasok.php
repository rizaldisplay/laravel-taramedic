<?php

namespace App\Listeners;

use App\Events\ApprovalRequestCancelled;
use App\Events\ApprovalRequestDecided;
use App\Events\ApprovalRequestResubmitted;
use App\Services\Pengadaan\ReturPemasokService;

/**
 * Menyelaraskan status Retur Pemasok dengan Pusat Persetujuan (jenis retur_pemasok); saat disetujui stok dikurangi.
 * Ditemukan otomatis oleh event discovery: jangan didaftarkan ulang manual.
 */
class SinkronReturPemasok
{
    public function __construct(private readonly ReturPemasokService $service) {}

    public function handleDecided(ApprovalRequestDecided $event): void
    {
        $this->service->sinkronKeputusan($event->request, $event->keputusan);
    }

    public function handleCancelled(ApprovalRequestCancelled $event): void
    {
        $this->service->sinkronPembatalan($event->request);
    }

    public function handleResubmitted(ApprovalRequestResubmitted $event): void
    {
        $this->service->sinkronPengajuanUlang($event->request);
    }
}
