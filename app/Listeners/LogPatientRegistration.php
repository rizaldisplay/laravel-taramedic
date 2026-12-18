<?php

namespace App\Listeners;

use App\Events\PatientRegistered;
use App\Services\AuditLogService;

class LogPatientRegistration
{
    /** Jejak audit di tabel audit_logs. Sengaja tidak mencatat NIK atau data pribadi lain. */
    public function handle(PatientRegistered $event): void
    {
        $patient = $event->patient;

        AuditLogService::record($event->registeredBy, 'patient.create', 'Pasien baru didaftarkan: '.$patient->nomor_rm, null, [
            'patient_id' => $patient->id,
            'nomor_rm' => $patient->nomor_rm,
            'ticket_id' => $event->ticketId,
        ], $patient);
    }
}
