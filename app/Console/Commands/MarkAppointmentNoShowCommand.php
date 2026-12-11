<?php

namespace App\Console\Commands;

use App\Enums\Appointment\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Console\Command;

/** Jadwal hari-hari sebelumnya yang tetap "booked" = pasien tidak datang (FHIR noshow). */
class MarkAppointmentNoShowCommand extends Command
{
    protected $signature = 'appointments:mark-noshow';

    protected $description = 'Tandai jadwal kunjungan yang sudah lewat dan tidak dihadiri sebagai Tidak Hadir';

    public function handle(): int
    {
        $count = Appointment::query()
            ->where('status', AppointmentStatus::Booked->value)
            ->whereDate('tanggal', '<', today())
            ->update([
                'status' => AppointmentStatus::NoShow->value,
                'slot_key' => null,
                'patient_day_key' => null,
                'updated_at' => now(),
            ]);

        $this->info("{$count} jadwal ditandai Tidak Hadir.");

        return self::SUCCESS;
    }
}
