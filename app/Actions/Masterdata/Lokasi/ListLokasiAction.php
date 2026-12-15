<?php

namespace App\Actions\Masterdata\Lokasi;

use App\Enums\Masterdata\Lokasi\TipeLokasi;
use App\Models\ServiceLocation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

final class ListLokasiAction
{
    public function execute(?string $search, ?string $status, ?string $tipe, int $page, int $perPage): LengthAwarePaginator
    {
        return ServiceLocation::query()
            ->with(['induk:id,name', 'facility:id,name', 'poli:id,name'])
            ->when($search, fn (Builder $q) => $q->search($search))
            ->when($status, fn (Builder $q) => $q->where('is_active', $status === 'Aktif'))
            ->when($tipe, fn (Builder $q) => $q->where('tipe', $tipe))
            ->orderBy('name')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Jumlah keseluruhan (tidak terpengaruh filter) + rincian per tipe.
     *
     * @return array{aktif: int, total: int, perTipe: array<string, array{total: int, aktif: int}>}
     */
    public function summary(): array
    {
        $baris = ServiceLocation::query()->selectRaw('tipe, is_active, count(*) as n')->groupBy('tipe', 'is_active')->get();
        $perTipe = collect(TipeLokasi::values())->mapWithKeys(fn (string $t) => [$t => ['total' => 0, 'aktif' => 0]])->all();
        foreach ($baris as $b) {
            $t = $b->tipe instanceof TipeLokasi ? $b->tipe->value : (string) $b->tipe;
            $perTipe[$t] ??= ['total' => 0, 'aktif' => 0];
            $perTipe[$t]['total'] += (int) $b->n;
            if ($b->is_active) {
                $perTipe[$t]['aktif'] += (int) $b->n;
            }
        }

        return [
            'aktif' => array_sum(array_column($perTipe, 'aktif')),
            'total' => array_sum(array_column($perTipe, 'total')),
            'perTipe' => $perTipe,
        ];
    }
}
