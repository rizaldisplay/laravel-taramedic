<?php

namespace App\Listeners;

use App\Events\ProdukObatChanged;
use App\Services\AuditLogService;

/** Endpoint lama /produk-obat. Master Farmasi (ProdukFarmasiService) mencatat audit sendiri. */
class LogProdukObatChange
{
    public function handle(ProdukObatChanged $event): void
    {
        $aksi = match ($event->aksi) {
            'dibuat' => 'create',
            'diubah' => 'update',
            default => 'status',
        };

        AuditLogService::record($event->userId, 'farmasi.produk.'.$aksi, 'Produk obat '.$event->aksi, null, [
            'id' => $event->produk->id,
            'kfa_code' => $event->produk->kfa_code,
        ], $event->produk);
    }
}
