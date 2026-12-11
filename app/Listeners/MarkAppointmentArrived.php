<?php

namespace App\Listeners;

use App\Enums\Appointment\AppointmentStatus;
use App\Events\VisitRegistered;
use App\Models\Appointment;

/**
 * Pasien yang punya jadwal lalu didaftarkan kunjungannya (poli & tanggal sama) =
 * FHIR Appointment.status "arrived", ditautkan ke kunjungan (calon Encounter).
 */
class MarkAppointmentArrived
{
    public function handle(VisitRegistered $event): void
    {
        $visit = $event->visit;

        Appointment::query()
            ->where('patient_id', $visit->patient_id)
            ->where('poli_id', $visit->poli_id)
            ->whereDate('tanggal', $visit->visit_date)
            ->where('status', AppointmentStatus::Booked->value)
            ->update(['status' => AppointmentStatus::Arrived->value, 'visit_id' => $visit->id, 'updated_at' => now()]);
    }
}
