<?php

namespace App\Listeners;

use App\Events\UnitPoliChanged;
use App\Services\AuditLogService;

class LogUnitPoliChange
{
    public function handle(UnitPoliChanged $event): void
    {
        $aksi = match ($event->aksi) {
            'dibuat' => 'create',
            'diubah' => 'update',
            'diaktifkan' => 'activate',
            default => 'deactivate',
        };

        AuditLogService::record($event->userId, 'unit_poli.'.$aksi, 'Unit & Poli '.$event->aksi.': '.$event->poli->name, null, [
            'poli_id' => $event->poli->id,
            'kode' => $event->poli->kode,
        ]);
    }
}
