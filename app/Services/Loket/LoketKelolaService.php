<?php

namespace App\Services\Loket;

use App\Actions\Queue\ReleaseCounter;
use App\Enums\Masterdata\Loket\TipeLoket;
use App\Exceptions\LoketConflictException;
use App\Models\Counter;
use App\Models\Service;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Manajemen Klinik > Organisasi > Loket Pelayanan: papan loket (semua loket + operator + layanan antrean),
 * layanan antrean yang dipanggil tiap loket (counter_service), urutan tampil, dan melepas operator.
 * Buat/ubah/status tetap lewat LoketCounterService (aturan loket pendaftaran terakhir + event audit).
 */
class LoketKelolaService
{
    public function __construct(private readonly ReleaseCounter $release) {}

    /** Semua loket, dikelompokkan per tipe di frontend; urut sort_order lalu nama. */
    public function papan(): Collection
    {
        $hariIni = today()->toDateString();

        return Counter::query()
            ->with(['poli:id,name', 'services:id,code,name,is_active', 'claimedBy:id,name'])
            ->withCount(['queueTickets as dilayani_hari_ini' => fn ($q) => $q->whereDate('queue_date', $hariIni)->where('status', 'completed')])
            ->ordered()
            ->get();
    }

    /** @return array{total: int, aktif: int, dipakai: int, perTipe: array<string, array{total: int, aktif: int}>} */
    public function ringkasan(Collection $loket): array
    {
        $perTipe = collect(TipeLoket::cases())->mapWithKeys(fn (TipeLoket $t) => [$t->value => [
            'total' => $loket->where('tipe', $t)->count(),
            'aktif' => $loket->where('tipe', $t)->where('is_active', true)->count(),
        ]])->all();

        return [
            'total' => $loket->count(),
            'aktif' => $loket->where('is_active', true)->count(),
            'dipakai' => $loket->whereNotNull('claimed_by_user_id')->count(),
            'perTipe' => $perTipe,
        ];
    }

    /** Layanan antrean (kiosk) yang bisa dihubungkan ke loket. */
    public function opsiLayanan(): Collection
    {
        return Service::query()->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name', 'is_active'])
            ->map(fn (Service $s): array => ['id' => $s->id, 'kode' => $s->code, 'nama' => $s->name, 'aktif' => (bool) $s->is_active])->values();
    }

    /** @param  list<int>  $serviceIds */
    public function simpanLayanan(Counter $loket, array $serviceIds, User $aktor): Counter
    {
        $lama = $loket->services()->pluck('services.id')->sort()->values()->all();
        $loket->services()->sync($serviceIds);

        AuditLogService::record($aktor->id, 'counter.services.update', 'Layanan antrean loket diubah: '.$loket->name, null, [
            'counter_id' => $loket->id, 'sebelum' => $lama, 'sesudah' => collect($serviceIds)->sort()->values()->all(),
        ]);

        return $loket->load('services:id,code,name,is_active');
    }

    /**
     * Urutan tampil (sort_order) mengikuti urutan id yang dikirim, mulai 1. Loket lain tidak disentuh.
     *
     * @param  list<int>  $ids
     */
    public function simpanUrutan(array $ids, User $aktor): void
    {
        DB::transaction(function () use ($ids) {
            foreach (array_values($ids) as $i => $id) {
                Counter::query()->whereKey($id)->update(['sort_order' => $i + 1]);
            }
        });

        AuditLogService::record($aktor->id, 'counter.reorder', 'Urutan loket diubah', null, ['urutan' => array_values($ids)]);
    }

    /** Lepas operator yang masih memegang loket (mis. lupa keluar). Petugas bisa mengambil loket itu lagi. */
    public function lepasOperator(Counter $loket, User $aktor): Counter
    {
        $operator = $loket->claimedBy;
        if (! $operator) {
            throw new LoketConflictException('loket', 'Loket ini sedang tidak dipakai petugas.');
        }

        $hasil = $this->release->handle($loket, $aktor, force: true);

        AuditLogService::record($aktor->id, 'counter.release', 'Operator dilepas dari loket: '.$loket->name, null, [
            'counter_id' => $loket->id, 'operator_id' => $operator->id,
        ]);

        return $hasil;
    }
}
