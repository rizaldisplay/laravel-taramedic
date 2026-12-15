<?php

namespace App\Listeners;

use App\Events\LokasiPelayananChanged;
use App\Services\AuditLogService;

class LogLokasiPelayananChange
{
    public function handle(LokasiPelayananChanged $event): void
    {
        $aksi = match ($event->aksi) {
            'dibuat' => 'create',
            'diubah' => 'update',
            'diaktifkan' => 'activate',
            default => 'deactivate',
        };

        AuditLogService::record($event->userId, 'service_location.'.$aksi, 'Lokasi pelayanan '.$event->aksi.': '.$event->lokasi->name, null, [
            'service_location_id' => $event->lokasi->id,
            'kode' => $event->lokasi->kode,
        ]);
    }
}
