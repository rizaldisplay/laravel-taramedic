<?php

namespace App\Actions\Appointment;

use App\Enums\Appointment\AppointmentStatus;
use App\Enums\Appointment\AppointmentType;
use App\Enums\Masterdata\UnitPoli\ModeLayanan;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Poli;
use App\Services\Appointment\AppointmentSlotService;
use App\Services\AuditLogService;
use App\Support\Sequence;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class CreateAppointment
{
    public function __construct(private readonly AppointmentSlotService $slots) {}

    /**
     * @param  array{patientId:int, poliId:int, dokterId:int, lokasiId:?int, jenis:AppointmentType, tanggal:string, jamMulai:string, catatan:?string}  $d
     */
    public function execute(array $d, ?int $userId): Appointment
    {
        try {
            $appointment = DB::transaction(function () use ($d, $userId) {
                // Kunci baris dokter: pemesanan serentak untuk dokter yang sama diproses berurutan.
                $doctor = Doctor::query()->with('healthWorker')->lockForUpdate()->findOrFail($d['dokterId']);
                $poli = Poli::query()->find($d['poliId'], ['id', 'name', 'mode_layanan']);
                if ($poli !== null && ! ($poli->mode_layanan ?? ModeLayanan::Hybrid)->menerimaJadwal()) {
                    throw AppointmentException::walkInOnly($poli->name);
                }
                $date = CarbonImmutable::parse($d['tanggal'])->startOfDay();

                $slot = $this->slots->findFree($doctor, $date, $d['jamMulai']);
                if ($slot === null) {
                    throw AppointmentException::slotTaken();
                }

                $mulai = $date->setTimeFromTimeString($slot['jamMulai']);
                $selesai = $date->setTimeFromTimeString($slot['jamSelesai']);
                $urutan = Sequence::next('appointment:'.now()->format('Ymd'));

                return Appointment::query()->create([
                    'kode' => sprintf('JK-%s-%04d', now()->format('Ymd'), $urutan),
                    'patient_id' => $d['patientId'],
                    'poli_id' => $d['poliId'],
                    'doctor_id' => $doctor->id,
                    'service_location_id' => $d['lokasiId'],
                    'appointment_type' => $d['jenis'],
                    'status' => AppointmentStatus::Booked,
                    'tanggal' => $date->toDateString(),
                    'jam_mulai' => $slot['jamMulai'],
                    'jam_selesai' => $slot['jamSelesai'],
                    'durasi_menit' => (int) $mulai->diffInMinutes($selesai),
                    'catatan' => $d['catatan'],
                    'slot_key' => Appointment::slotKey($doctor->id, $date->toDateString(), $slot['jamMulai']),
                    'patient_day_key' => Appointment::patientDayKey($d['patientId'], $d['poliId'], $date->toDateString()),
                    'created_by' => $userId,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            throw str_contains($e->getMessage(), 'patient_day_key')
                ? AppointmentException::duplicate()
                : AppointmentException::slotTaken();
        }

        // Audit tanpa PHI: hanya id.
        AuditLogService::record($userId, 'appointment.create', 'Jadwal kunjungan dibuat', null, [
            'appointment_id' => $appointment->id, 'patient_id' => $appointment->patient_id,
        ]);

        return $appointment;
    }
}
