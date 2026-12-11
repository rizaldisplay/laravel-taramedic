<?php

namespace App\Services;

use App\Actions\Registrasi\Visit\CreateVisit;
use App\DTOs\Registrasi\VisitData;
use App\Enums\Masterdata\Loket\TipeLoket;
use App\Enums\Patient\CaraMasuk;
use App\Enums\Patient\JenisLayanan;
use App\Enums\Patient\JenisPembayaran;
use App\Enums\Patient\Penjamin;
use App\Enums\Patient\Prioritas;
use App\Exceptions\DuplicateVisitException;
use App\Models\Counter;
use App\Models\Doctor;
use App\Models\Poli;
use App\Models\ServiceLocation;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\UniqueConstraintViolationException;

final class VisitService
{
    public function __construct(private readonly CreateVisit $createVisit) {}

    /** Semua opsi dropdown pendaftaran kunjungan (kunci camelCase sesuai frontend; bentuk tidak berubah). */
    public function options(?User $user): array
    {
        return [
            'poli' => Poli::query()->where('is_active', true)->where('untuk_antrean', true)->orderBy('name')->get()
                ->map(fn (Poli $p) => ['id' => $p->id, 'nama' => $p->name])->all(),
            'dokter' => Doctor::query()->available()->with('healthWorker')->get()
                ->sortBy(fn (Doctor $d) => $d->displayName())
                ->map(fn (Doctor $d) => ['id' => $d->id, 'nama' => $d->displayName(), 'poliId' => $d->poli_id])
                ->values()->all(),
            'jenisLayanan' => JenisLayanan::values(),
            'caraMasuk' => CaraMasuk::values(),
            'penjamin' => Penjamin::values(),
            'jenisPembayaran' => JenisPembayaran::values(),
            'prioritas' => Prioritas::values(),
            // Sama dengan aturan validasi StoreVisitRequest: master Loket aktif bertipe Ruang Pendaftaran
            // (id = counter yang dipakai kontroler antrean, sehingga loket terisi otomatis dari antrean).
            'loket' => Counter::query()->active()->where('tipe', TipeLoket::Pendaftaran->value)->ordered()->get()
                ->map(fn (Counter $c) => ['id' => $c->id, 'nama' => $c->name])->all(),
            // Gedung/Lantai bukan tempat pelayanan (ditolak validasi). poliId: frontend menyaring per poli.
            'lokasi' => ServiceLocation::query()->where('is_active', true)->whereNotIn('tipe', ['Gedung', 'Lantai'])
                ->orderBy('name')->get()
                ->map(fn (ServiceLocation $l) => ['id' => $l->id, 'nama' => $l->name, 'poliId' => $l->poli_id])->all(),
            'petugas' => ['id' => $user?->id, 'nama' => $user?->name ?? '-'],
        ];
    }

    public function register(VisitData $data, ?int $registeredBy = null): Visit
    {
        try {
            $visit = $this->createVisit->execute($data, $registeredBy);
        } catch (UniqueConstraintViolationException) {
            throw DuplicateVisitException::today();
        }

        return $visit->load(['poli', 'doctor.healthWorker', 'location']);
    }
}
