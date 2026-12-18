<?php

namespace App\Listeners;

use App\Events\ApprovalRequestCancelled;
use App\Events\ApprovalRequestDecided;
use App\Events\ApprovalRequestResubmitted;
use App\Services\Persediaan\TransaksiStokService;

/**
 * Menyelaraskan dokumen Transaksi Stok (opname/koreksi = penyesuaian_stok, pemusnahan = pemusnahan_obat) dengan
 * Pusat Persetujuan; saat disetujui mutasi stok ditulis. Ditemukan otomatis oleh event discovery.
 */
class SinkronTransaksiStok
{
    public function __construct(private readonly TransaksiStokService $service) {}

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
