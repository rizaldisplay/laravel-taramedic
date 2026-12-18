<?php

namespace App\Listeners;

use App\Events\TarifObatChanged;
use App\Services\AuditLogService;

/** Endpoint lama /tarif-obat. Master Farmasi (TarifFarmasiService) mencatat audit sendiri. */
class LogTarifObatChange
{
    public function handle(TarifObatChanged $event): void
    {
        AuditLogService::record($event->userId, 'farmasi.tarif.'.$event->aksi, 'Tarif obat '.$event->aksi, null, [
            'id' => $event->tarif->id,
            'produkId' => (int) $event->tarif->drug_product_id,
            'penjamin' => $event->tarif->penjamin->value,
        ], $event->tarif);
    }
}
