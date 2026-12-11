<?php

namespace App\Actions\Registrasi\Monitoring;

use App\Enums\Appointment\AppointmentStatus;
use App\Enums\Masterdata\Loket\TipeLoket;
use App\Enums\QueueTicketStatus;
use App\Models\Appointment;
use App\Models\Counter;
use App\Models\QueueTicket;
use App\Models\Visit;
use Illuminate\Support\Collection;

/**
 * Monitoring pendaftaran & kunjungan: satu baris per "rekam" dalam rentang tanggal, dari tiga sumber:
 * - Kunjungan (visits) — beserta nomor antrean asal (visits.ticket_id) dan jadwal asal (appointments.visit_id)
 * - Jadwal kunjungan yang belum menjadi kunjungan (Terjadwal / Tidak Hadir / Dibatalkan)
 * - Tiket antrean pendaftaran yang belum dibuatkan kunjungan (pasien belum diketahui)
 *
 * Tanpa NIK / No. HP: identitas cukup nama & No. RM.
 */
final class BuildRegistrationMonitoring
{
    public const STATUS = [
        'Terjadwal', 'Belum Dibuat Kunjungan', 'Menunggu', 'Sedang Dilayani', 'Selesai', 'Tidak Hadir', 'Dibatalkan',
    ];

    /**
     * @param  array{dari:string, sampai:string, status:?string, q:?string}  $f
     * @return array{rows: Collection<int, array<string, mixed>>, ringkasan: array<string, int>}
     */
    public function execute(array $f): array
    {
        $rows = $this->visits($f['dari'], $f['sampai'])
            ->concat($this->appointments($f['dari'], $f['sampai']))
            ->concat($this->tickets($f['dari'], $f['sampai']));

        if ($f['q']) {
            $term = mb_strtolower($f['q']);
            $rows = $rows->filter(fn (array $r) => collect([
                $r['pasien']['nama'] ?? null, $r['pasien']['nomorRM'] ?? null, $r['nomorAntrean'],
                $r['nomorKunjungan'], $r['jadwal']['kode'] ?? null,
            ])->filter()->contains(fn (string $v) => str_contains(mb_strtolower($v), $term)));
        }

        // Ringkasan dihitung sebelum filter status, agar kartu tetap menunjukkan seluruh rentang.
        $ringkasan = ['total' => $rows->count()];
        foreach (self::STATUS as $s) {
            $ringkasan[$s] = $rows->where('status', $s)->count();
        }

        if ($f['status']) {
            $rows = $rows->where('status', $f['status']);
        }

        $rows = $rows->sort(fn (array $a, array $b) => [$b['tanggal'], $a['urut']] <=> [$a['tanggal'], $b['urut']])
            ->values()
            ->map(function (array $r) {
                unset($r['urut']);

                return $r;
            });

        return ['rows' => $rows, 'ringkasan' => $ringkasan];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function visits(string $dari, string $sampai): Collection
    {
        $visits = Visit::query()
            ->with(['patient:id,nama_lengkap,nomor_rm', 'poli:id,name', 'doctor.healthWorker'])
            ->whereDate('visit_date', '>=', $dari)->whereDate('visit_date', '<=', $sampai)
            ->get();

        $ticketIds = $visits->pluck('ticket_id')->filter(fn ($id) => ctype_digit((string) $id))->map('intval');
        $tickets = QueueTicket::query()->whereIn('id', $ticketIds)->get(['id', 'ticket_number', 'issued_at', 'called_at'])->keyBy('id');
        $appointments = Appointment::query()->whereIn('visit_id', $visits->pluck('id'))->get(['id', 'kode', 'visit_id', 'jam_mulai'])->keyBy('visit_id');

        return $visits->map(function (Visit $v) use ($tickets, $appointments) {
            $ticket = ctype_digit((string) $v->ticket_id) ? $tickets->get((int) $v->ticket_id) : null;
            $apt = $appointments->get($v->id);

            return $this->row(
                id: 'kunjungan-'.$v->id,
                sumber: 'kunjungan',
                tanggal: $v->visit_date->format('Y-m-d'),
                urut: $ticket?->issued_at?->format('H:i') ?? $v->registered_at->format('H:i'),
                pasien: $v->patient ? ['id' => $v->patient->id, 'nama' => $v->patient->nama_lengkap, 'nomorRM' => $v->patient->nomor_rm] : null,
                nomorAntrean: $ticket?->ticket_number,
                waktuAmbil: $ticket?->issued_at?->format('H:i'),
                waktuPanggil: $ticket?->called_at?->format('H:i'),
                waktuDaftar: $v->registered_at->format('H:i'),
                jadwal: $apt ? ['kode' => $apt->kode, 'jam' => $apt->jamMulai()] : null,
                poli: $v->poli?->name,
                dokter: $v->doctor?->displayName(),
                nomorKunjungan: $v->nomor_kunjungan,
                status: match (mb_strtolower((string) $v->status)) {
                    'dipanggil', 'diperiksa', 'sedang diperiksa', 'dilayani' => 'Sedang Dilayani',
                    'selesai' => 'Selesai',
                    'batal', 'dibatalkan' => 'Dibatalkan',
                    default => 'Menunggu', // Terdaftar = menunggu dilayani di poli
                },
                keterangan: $apt ? 'Dari jadwal '.$apt->kode : null,
            );
        });
    }

    /** Jadwal yang belum menjadi kunjungan. @return Collection<int, array<string, mixed>> */
    private function appointments(string $dari, string $sampai): Collection
    {
        return Appointment::query()
            ->with(['patient:id,nama_lengkap,nomor_rm', 'poli:id,name', 'doctor.healthWorker'])
            ->whereDate('tanggal', '>=', $dari)->whereDate('tanggal', '<=', $sampai)
            ->whereNull('visit_id')
            ->get()
            ->map(fn (Appointment $a) => $this->row(
                id: 'jadwal-'.$a->id,
                sumber: 'jadwal',
                tanggal: $a->tanggal->format('Y-m-d'),
                urut: $a->jamMulai(),
                pasien: $a->patient ? ['id' => $a->patient->id, 'nama' => $a->patient->nama_lengkap, 'nomorRM' => $a->patient->nomor_rm] : null,
                nomorAntrean: null,
                waktuAmbil: null,
                waktuPanggil: null,
                waktuDaftar: null,
                jadwal: ['kode' => $a->kode, 'jam' => $a->jamMulai()],
                poli: $a->poli?->name,
                dokter: $a->doctor?->displayName(),
                nomorKunjungan: null,
                poliId: $a->poli_id,
                dokterId: $a->doctor_id,
                status: match ($a->status) {
                    AppointmentStatus::Cancelled => 'Dibatalkan',
                    AppointmentStatus::NoShow => 'Tidak Hadir',
                    default => 'Terjadwal',
                },
                keterangan: $a->status === AppointmentStatus::Cancelled ? $a->alasan_batal : $a->appointment_type->label(),
            ));
    }

    /** Tiket antrean pendaftaran tanpa kunjungan. @return Collection<int, array<string, mixed>> */
    private function tickets(string $dari, string $sampai): Collection
    {
        $serviceIds = Counter::query()->where('tipe', TipeLoket::Pendaftaran->value)
            ->with('services:id')->get()->flatMap(fn (Counter $c) => $c->services->pluck('id'))->unique();

        $linked = Visit::query()->whereNotNull('ticket_id')
            ->whereDate('visit_date', '>=', $dari)->whereDate('visit_date', '<=', $sampai)
            ->pluck('ticket_id')->filter(fn ($id) => ctype_digit((string) $id))->map('intval');

        return QueueTicket::query()
            ->whereIn('service_id', $serviceIds)
            ->whereDate('queue_date', '>=', $dari)->whereDate('queue_date', '<=', $sampai)
            ->whereNotIn('id', $linked)
            ->get(['id', 'ticket_number', 'queue_date', 'status', 'issued_at', 'called_at'])
            ->map(fn (QueueTicket $t) => $this->row(
                id: 'antrean-'.$t->id,
                sumber: 'antrean',
                tanggal: $t->queue_date->format('Y-m-d'),
                urut: $t->issued_at?->format('H:i') ?? '00:00',
                pasien: null,
                nomorAntrean: $t->ticket_number,
                waktuAmbil: $t->issued_at?->format('H:i'),
                waktuPanggil: $t->called_at?->format('H:i'),
                waktuDaftar: null,
                jadwal: null,
                poli: null,
                dokter: null,
                nomorKunjungan: null,
                status: $t->status === QueueTicketStatus::NoShow ? 'Tidak Hadir' : 'Belum Dibuat Kunjungan',
                keterangan: 'Antrean: '.$t->status->label(),
            ));
    }

    /** @return array<string, mixed> */
    private function row(
        string $id, string $sumber, string $tanggal, string $urut, ?array $pasien, ?string $nomorAntrean,
        ?string $waktuAmbil, ?string $waktuPanggil, ?string $waktuDaftar, ?array $jadwal, ?string $poli,
        ?string $dokter, ?string $nomorKunjungan, string $status, ?string $keterangan,
        ?int $poliId = null, ?int $dokterId = null,
    ): array {
        return compact('id', 'sumber', 'tanggal', 'urut', 'pasien', 'nomorAntrean', 'waktuAmbil', 'waktuPanggil',
            'waktuDaftar', 'jadwal', 'poli', 'dokter', 'nomorKunjungan', 'status', 'keterangan', 'poliId', 'dokterId');
    }
}
