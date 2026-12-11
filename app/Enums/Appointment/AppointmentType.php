<?php

namespace App\Enums\Appointment;

/** FHIR Appointment.appointmentType, CodeSystem HL7 v2-0276. */
enum AppointmentType: string
{
    case Followup = 'FOLLOWUP';
    case Routine = 'ROUTINE';
    case Checkup = 'CHECKUP';

    public const SYSTEM = 'http://terminology.hl7.org/CodeSystem/v2-0276';

    public function label(): string
    {
        return match ($this) {
            self::Followup => 'Kontrol Ulang',
            self::Routine => 'Kunjungan Rutin',
            self::Checkup => 'Pemeriksaan Kesehatan',
        };
    }

    /** Display resmi kode v2-0276. */
    public function display(): string
    {
        return match ($this) {
            self::Followup => 'A follow up visit from a previous appointment',
            self::Routine => 'Routine appointment - default if not valued',
            self::Checkup => 'A routine check-up, such as an annual physical',
        };
    }
}
