<?php

namespace App\Listeners;

use App\Events\ApprovalRequestCancelled;
use App\Events\ApprovalRequestDecided;
use App\Events\ApprovalRequestResubmitted;
use App\Services\Pengadaan\PermintaanPengadaanService;

/**
 * Menyelaraskan status Permintaan Pengadaan dengan Pusat Persetujuan.
 * Ditemukan otomatis oleh event discovery (satu method per event): jangan didaftarkan ulang manual.
 */
class SinkronPermintaanPengadaan
{
    public function __construct(private readonly PermintaanPengadaanService $service) {}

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
