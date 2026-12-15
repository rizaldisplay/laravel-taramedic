<?php

namespace App\Listeners;

use App\Events\ApprovalRequestCancelled;
use App\Events\ApprovalRequestDecided;
use App\Events\ApprovalRequestResubmitted;
use App\Services\Pengadaan\PesananPembelianService;

/**
 * Menyelaraskan status Pesanan Pembelian dengan Pusat Persetujuan (jenis purchase_order).
 * Ditemukan otomatis oleh event discovery: jangan didaftarkan ulang manual.
 */
class SinkronPesananPembelian
{
    public function __construct(private readonly PesananPembelianService $service) {}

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
