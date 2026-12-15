<?php

namespace App\Listeners;

use App\Events\LoketChanged;
use App\Services\AuditLogService;

/** Ditemukan otomatis (event discovery); jangan didaftarkan ulang manual (tercatat dua kali). */
class LogLoketChange
{
    public function handle(LoketChanged $event): void
    {
        $aksi = match ($event->aksi) {
            'dibuat' => 'create',
            'diubah' => 'update',
            'diaktifkan' => 'activate',
            default => 'deactivate',
        };

        AuditLogService::record($event->userId, 'counter.'.$aksi, 'Loket '.$event->aksi.': '.$event->loket->name, null, [
            'counter_id' => $event->loket->id,
            'code' => $event->loket->code,
        ]);
    }
}
