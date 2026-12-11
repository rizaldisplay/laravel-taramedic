<?php

namespace App\Actions\Display;

use App\Enums\Hari;
use App\Models\Doctor;
use App\Models\WorkerScheduleDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Jadwal praktik dokter hari ini untuk layar TV antrean (endpoint publik).
 *
 * Sumber: jadwal mingguan SDMK (`worker_schedule_days`) dokter yang tersedia
 * hari ini (`Doctor::available()`), sama dengan dasar slot penjadwalan.
 * Isinya hanya informasi layanan yang memang dipajang di klinik: nama dokter
 * bergelar, spesialisasi, poli, dan jam praktik. Tanpa NIK, foto, atau kontak.
 */
class GetTodayDoctorSchedule
{
    private const LIMIT = 30;

    /**
     * @param  int|null  $poliId  null = semua unit
     * @return array{hari: string, tanggal: string, data: list<array<string, string|null>>}
     */
    public function handle(?int $poliId): array
    {
        $now = CarbonImmutable::now(config('sdmk.timezone', 'Asia/Jakarta'));
        $hari = Hari::cases()[$now->dayOfWeekIso - 1]->value;

        $doctors = Doctor::query()
            ->available()
            ->whereNotNull('doctors.health_worker_id')
            ->when($poliId !== null, fn (Builder $q) => $q->where('doctors.poli_id', $poliId))
            ->with(['poli:id,name', 'healthWorker:id,gelar_depan,nama_lengkap,gelar_belakang,spesialisasi,schedule_status'])
            ->get();

        $days = WorkerScheduleDay::query()
            ->whereIn('health_worker_id', $doctors->pluck('health_worker_id')->unique())
            ->where('hari', $hari)
            ->where('aktif', true)
            ->where('status', 'Aktif')
            ->whereNotNull('jam_mulai')
            ->whereNotNull('jam_selesai')
            ->get()
            ->keyBy('health_worker_id');

        $rows = $doctors
            ->filter(function (Doctor $doctor) use ($days): bool {
                $status = $doctor->healthWorker?->schedule_status;

                return $days->has($doctor->health_worker_id) && ($status === null || $status === 'Aktif');
            })
            ->map(function (Doctor $doctor) use ($days, $now): array {
                $day = $days->get($doctor->health_worker_id);
                $mulai = substr((string) $day->jam_mulai, 0, 5);
                $selesai = substr((string) $day->jam_selesai, 0, 5);
                $jam = $now->format('H:i');

                return [
                    'id' => (string) $doctor->id,
                    'nama' => $doctor->displayName(),
                    'spesialisasi' => $doctor->healthWorker?->spesialisasi ?: null,
                    'poli' => $doctor->poli?->name,
                    'jamMulai' => $mulai,
                    'jamSelesai' => $selesai,
                    'istirahatMulai' => $day->istirahat_mulai ? substr((string) $day->istirahat_mulai, 0, 5) : null,
                    'istirahatSelesai' => $day->istirahat_selesai ? substr((string) $day->istirahat_selesai, 0, 5) : null,
                    'status' => match (true) {
                        $jam < $mulai => 'akan_praktik',
                        $jam >= $selesai => 'selesai',
                        default => 'praktik',
                    },
                ];
            })
            ->sortBy([['jamMulai', 'asc'], ['nama', 'asc']])
            ->take(self::LIMIT)
            ->values()
            ->all();

        return [
            'hari' => $hari,
            'tanggal' => $now->toDateString(),
            'data' => $rows,
        ];
    }
}
