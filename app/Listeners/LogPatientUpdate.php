<?php

namespace App\Listeners;

use App\Events\PatientUpdated;
use App\Services\AuditLogService;
use App\Support\AuditMask;

class LogPatientUpdate
{
    /** Jejak audit: kolom yang berubah + nilai sebelum/sesudah (nomor identitas & HP disamarkan). */
    public function handle(PatientUpdated $event): void
    {
        $patient = $event->patient;

        AuditLogService::record($event->updatedBy, 'patient.update', 'Data pasien diubah: '.$patient->nomor_rm, null, [
            'patient_id' => $patient->id,
            'nomor_rm' => $patient->nomor_rm,
            'changed_fields' => $event->changedFields,
            'perubahan' => AuditMask::perubahan($event->perubahan),
        ], $patient);
    }
}
