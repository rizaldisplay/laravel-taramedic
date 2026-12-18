<?php

namespace App\Listeners;

use App\Events\ApprovalRequestCancelled;
use App\Events\ApprovalRequestDecided;
use App\Services\Pengadaan\PembayaranPemasokService;

/**
 * Menyelaraskan status Pembayaran Pemasok dengan Pusat Persetujuan (jenis pembayaran_pemasok); saat disetujui
 * nominal dialokasikan ke faktur. Jenis ini tidak bisa dikembalikan, jadi tidak ada pengajuan ulang.
 * Ditemukan otomatis oleh event discovery: jangan didaftarkan ulang manual.
 */
class SinkronPembayaranPemasok
{
    public function __construct(private readonly PembayaranPemasokService $service) {}

    public function handleDecided(ApprovalRequestDecided $event): void
    {
        $this->service->sinkronKeputusan($event->request, $event->keputusan);
    }

    public function handleCancelled(ApprovalRequestCancelled $event): void
    {
        $this->service->sinkronPembatalan($event->request);
    }
}
