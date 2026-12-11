<?php

namespace App\Services\Appointment;

use App\Actions\Appointment\CancelAppointment;
use App\Actions\Appointment\CreateAppointment;
use App\Enums\Appointment\AppointmentStatus;
use App\Enums\Appointment\AppointmentType;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Poli;
use App\Models\ServiceLocation;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Fasad domain penjadwalan kunjungan (dipanggil controller). */
final class AppointmentService
{
    /** Jadwal paling jauh 12 bulan ke depan. */
    public const HORIZON_HARI = 365;

    private const RELASI = ['patient', 'poli', 'doctor.healthWorker', 'location', 'visit'];

    public function __construct(
        private readonly AppointmentSlotService $slots,
        private readonly CreateAppointment $create,
        private readonly CancelAppointment $cancel,
    ) {}

    /** @return array<string, mixed> */
    public function options(): array
    {
        return [
            'poli' => Poli::query()->where('is_active', true)->where('untuk_antrean', true)->orderBy('name')->get()
                ->map(fn (Poli $p) => ['id' => $p->id, 'nama' => $p->name])->all(),
            'dokter' => Doctor::query()->available()->with('healthWorker')->get()
                ->sortBy(fn (Doctor $d) => $d->displayName())
                ->map(fn (Doctor $d) => [
                    'id' => $d->id,
                    'nama' => $d->displayName(),
                    'poliId' => $d->poli_id,
                    'punyaJadwal' => $this->slots->hasSchedule($d),
                ])->values()->all(),
            'lokasi' => ServiceLocation::query()->where('is_active', true)->whereNotIn('tipe', ['Gedung', 'Lantai'])
                ->orderBy('name')->get()
                ->map(fn (ServiceLocation $l) => ['id' => $l->id, 'nama' => $l->name, 'poliId' => $l->poli_id])->all(),
            'jenis' => array_map(fn (AppointmentType $t) => ['value' => $t->value, 'label' => $t->label()], AppointmentType::cases()),
            'status' => array_map(fn (AppointmentStatus $s) => ['value' => $s->value, 'label' => $s->label()], AppointmentStatus::cases()),
            'horizonHari' => self::HORIZON_HARI,
        ];
    }

    /** @return array<string, mixed> */
    public function slots(Doctor $doctor, CarbonImmutable $date): array
    {
        $doctor->loadMissing('healthWorker');

        return ['tanggal' => $date->toDateString(), ...$this->slots->forDoctor($doctor, $date)];
    }

    /** @param array{tanggal:string, status:?string, q:?string} $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        $query = Appointment::query()->with(self::RELASI)
            ->whereDate('tanggal', $f['tanggal'])
            ->when($f['status'], fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($f['q'], function (Builder $q, string $term) {
                $like = '%'.mb_strtolower($term).'%';
                $q->where(fn (Builder $w) => $w
                    ->whereHas('patient', fn (Builder $p) => $p
                        ->whereRaw('LOWER(nama_lengkap) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(nomor_rm) LIKE ?', [$like]))
                    ->orWhereHas('doctor', fn (Builder $d) => $d->whereRaw('LOWER(name) LIKE ?', [$like])));
            })
            ->orderBy('jam_mulai')->orderBy('id');

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /** Jadwal aktif hari ini & berikutnya (untuk kartu ringkasan). @return array<string, mixed> */
    public function ringkasan(int $limit = 8): array
    {
        $today = today()->toDateString();
        $aktif = fn () => Appointment::query()->whereIn('status', [AppointmentStatus::Booked->value, AppointmentStatus::Arrived->value]);

        return [
            'tanggal' => $today,
            'hariIni' => $aktif()->with(self::RELASI)->whereDate('tanggal', $today)
                ->orderBy('jam_mulai')->limit($limit)->get(),
            'totalHariIni' => $aktif()->whereDate('tanggal', $today)->count(),
            'mendatang' => $aktif()->with(self::RELASI)->whereDate('tanggal', '>', $today)
                ->orderBy('tanggal')->orderBy('jam_mulai')->limit($limit)->get(),
            'totalMendatang' => $aktif()->whereDate('tanggal', '>', $today)->count(),
        ];
    }

    public function create(array $data, ?int $userId): Appointment
    {
        return $this->create->execute($data, $userId)->load(self::RELASI);
    }

    public function cancel(Appointment $appointment, string $alasan, ?int $userId): Appointment
    {
        return $this->cancel->execute($appointment, $alasan, $userId)->load(self::RELASI);
    }
}
