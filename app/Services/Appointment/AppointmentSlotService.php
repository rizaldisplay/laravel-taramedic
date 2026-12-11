<?php

namespace App\Services\Appointment;

use App\Enums\Appointment\AppointmentStatus;
use App\Enums\Hari;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\WorkerScheduleDay;
use Carbon\CarbonImmutable;

/**
 * Menghasilkan slot (FHIR R4 `Slot`) dari jadwal praktik mingguan SDMK (worker_schedule_days):
 * jam praktik dipotong per durasi slot, dikurangi jam istirahat, dibatasi kuota harian.
 *
 * Status slot memakai kode FHIR SlotStatus:
 * - free             : bisa dipesan
 * - busy             : sudah dipesan
 * - busy-unavailable : waktunya lewat atau kuota harian penuh
 */
final class AppointmentSlotService
{
    public const DEFAULT_DURASI = 15;

    /**
     * @return array{
     *   hari: string,
     *   jadwal: array{jamMulai: string, jamSelesai: string, durasi: int, kuota: int|null}|null,
     *   terisi: int,
     *   slots: list<array{jamMulai: string, jamSelesai: string, status: string}>
     * }
     */
    public function forDoctor(Doctor $doctor, CarbonImmutable $date): array
    {
        $hari = Hari::cases()[$date->dayOfWeekIso - 1]->value;
        $day = $this->scheduleDay($doctor, $hari);

        if ($day === null) {
            return ['hari' => $hari, 'jadwal' => null, 'terisi' => 0, 'slots' => []];
        }

        $worker = $doctor->healthWorker;
        $durasi = (int) ($day->durasi_slot ?: $worker?->service_duration ?: self::DEFAULT_DURASI);
        $kuota = $day->kuota ?: $worker?->daily_capacity ?: null;

        $taken = Appointment::query()
            ->where('doctor_id', $doctor->id)
            ->whereDate('tanggal', $date->toDateString())
            ->whereIn('status', AppointmentStatus::occupying())
            ->pluck('jam_mulai')
            ->map(fn ($t) => substr((string) $t, 0, 5))
            ->all();
        $terisi = count($taken);
        $kuotaPenuh = $kuota !== null && $terisi >= $kuota;

        $now = CarbonImmutable::now();
        $slots = [];
        foreach ($this->times($date, $day, $durasi) as [$mulai, $selesai]) {
            $jam = $mulai->format('H:i');
            $status = match (true) {
                in_array($jam, $taken, true) => 'busy',
                $mulai->lessThanOrEqualTo($now), $kuotaPenuh => 'busy-unavailable',
                default => 'free',
            };
            $slots[] = ['jamMulai' => $jam, 'jamSelesai' => $selesai->format('H:i'), 'status' => $status];
        }

        return [
            'hari' => $hari,
            'jadwal' => [
                'jamMulai' => substr((string) $day->jam_mulai, 0, 5),
                'jamSelesai' => substr((string) $day->jam_selesai, 0, 5),
                'durasi' => $durasi,
                'kuota' => $kuota,
            ],
            'terisi' => $terisi,
            'slots' => $slots,
        ];
    }

    /** Slot bebas yang cocok dengan jam mulai, atau null. */
    public function findFree(Doctor $doctor, CarbonImmutable $date, string $jamMulai): ?array
    {
        foreach ($this->forDoctor($doctor, $date)['slots'] as $slot) {
            if ($slot['jamMulai'] === $jamMulai) {
                return $slot['status'] === 'free' ? $slot : null;
            }
        }

        return null;
    }

    public function hasSchedule(Doctor $doctor): bool
    {
        return $doctor->health_worker_id !== null
            && WorkerScheduleDay::query()
                ->where('health_worker_id', $doctor->health_worker_id)
                ->where('aktif', true)
                ->where('status', 'Aktif')
                ->whereNotNull('jam_mulai')
                ->exists();
    }

    private function scheduleDay(Doctor $doctor, string $hari): ?WorkerScheduleDay
    {
        $worker = $doctor->healthWorker;
        if ($worker === null || ($worker->schedule_status !== null && $worker->schedule_status !== 'Aktif')) {
            return null;
        }

        return WorkerScheduleDay::query()
            ->where('health_worker_id', $worker->id)
            ->where('hari', $hari)
            ->where('aktif', true)
            ->where('status', 'Aktif')
            ->whereNotNull('jam_mulai')
            ->whereNotNull('jam_selesai')
            ->first();
    }

    /** @return iterable<array{CarbonImmutable, CarbonImmutable}> */
    private function times(CarbonImmutable $date, WorkerScheduleDay $day, int $durasi): iterable
    {
        $at = fn (?string $jam) => $jam ? $date->setTimeFromTimeString(substr($jam, 0, 5)) : null;

        $mulai = $at($day->jam_mulai);
        $akhir = $at($day->jam_selesai);
        $istirahatMulai = $at($day->istirahat_mulai);
        $istirahatSelesai = $at($day->istirahat_selesai);

        // Batas pengaman bila data jadwal rusak.
        for ($i = 0; $i < 500 && $mulai->addMinutes($durasi)->lessThanOrEqualTo($akhir); $i++) {
            $selesai = $mulai->addMinutes($durasi);

            if ($istirahatMulai && $istirahatSelesai && $mulai->lessThan($istirahatSelesai) && $selesai->greaterThan($istirahatMulai)) {
                $mulai = $istirahatSelesai;

                continue;
            }

            yield [$mulai, $selesai];
            $mulai = $selesai;
        }
    }
}
