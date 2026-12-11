<?php

namespace App\Actions\Appointment;

use App\Enums\Appointment\AppointmentStatus;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

final class CancelAppointment
{
    public function execute(Appointment $appointment, string $alasan, ?int $userId): Appointment
    {
        DB::transaction(function () use ($appointment, $alasan, $userId) {
            $locked = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
            if ($locked->status !== AppointmentStatus::Booked) {
                throw AppointmentException::notCancellable();
            }

            // Lepas kunci unik agar slot & tanggal bisa dipesan lagi.
            $locked->update([
                'status' => AppointmentStatus::Cancelled,
                'alasan_batal' => $alasan,
                'slot_key' => null,
                'patient_day_key' => null,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
            ]);
        });

        AuditLogService::record($userId, 'appointment.cancel', 'Jadwal kunjungan dibatalkan', null, [
            'appointment_id' => $appointment->id,
        ]);

        return $appointment->refresh();
    }
}
