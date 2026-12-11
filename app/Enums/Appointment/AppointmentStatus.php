<?php

namespace App\Enums\Appointment;

/** FHIR R4 AppointmentStatus (subset yang dipakai klinik). Nilai = kode FHIR. */
enum AppointmentStatus: string
{
    case Booked = 'booked';
    case Arrived = 'arrived';
    case Fulfilled = 'fulfilled';
    case Cancelled = 'cancelled';
    case NoShow = 'noshow';

    public function label(): string
    {
        return match ($this) {
            self::Booked => 'Terjadwal',
            self::Arrived => 'Hadir',
            self::Fulfilled => 'Selesai',
            self::Cancelled => 'Dibatalkan',
            self::NoShow => 'Tidak Hadir',
        };
    }

    /** Status yang masih menempati slot dokter. */
    public function occupiesSlot(): bool
    {
        return in_array($this, [self::Booked, self::Arrived, self::Fulfilled], true);
    }

    /** @return list<string> */
    public static function occupying(): array
    {
        return [self::Booked->value, self::Arrived->value, self::Fulfilled->value];
    }
}
