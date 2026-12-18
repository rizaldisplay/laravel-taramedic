<?php

namespace App\Listeners;

use App\Events\VisitRegistered;
use App\Services\AuditLogService;

class LogVisitRegistration
{
    public function handle(VisitRegistered $event): void
    {
        $visit = $event->visit;

        AuditLogService::record($event->registeredBy, 'visit.create', 'Kunjungan didaftarkan: '.$visit->nomor_kunjungan, null, [
            'visit_id' => $visit->id,
            'nomor_kunjungan' => $visit->nomor_kunjungan,
            'patient_id' => $visit->patient_id,
            'poli_id' => $visit->poli_id,
            'doctor_id' => $visit->doctor_id,
            'penjamin' => $visit->getRawOriginal('penjamin'),
            'ticket_id' => $visit->ticket_id,
        ], $visit);
    }
}
