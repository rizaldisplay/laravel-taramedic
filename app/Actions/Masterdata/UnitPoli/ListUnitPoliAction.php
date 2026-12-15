<?php

namespace App\Actions\Masterdata\UnitPoli;

use App\Enums\Masterdata\UnitPoli\JenisUnit;
use App\Models\Poli;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

final class ListUnitPoliAction
{
    public function execute(?string $search, ?string $status, ?string $jenis, int $page, int $perPage): LengthAwarePaginator
    {
        return Poli::query()
            ->with('facility:id,name')
            ->when($search, fn (Builder $q) => $q->search($search))
            ->when($status, fn (Builder $q) => $q->where('is_active', $status === 'Aktif'))
            ->when($jenis, fn (Builder $q) => $q->where('jenis', $jenis))
            ->orderBy('name')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Jumlah keseluruhan (tidak terpengaruh filter) + rincian per jenis.
     *
     * @return array{aktif: int, total: int, perJenis: array<string, array{total: int, aktif: int}>}
     */
    public function summary(): array
    {
        $baris = Poli::query()
            ->selectRaw('jenis, count(*) as total, sum(case when is_active then 1 else 0 end) as aktif')
            ->groupBy('jenis')
            ->get();

        $perJenis = [];
        foreach (JenisUnit::cases() as $jenis) {
            $b = $baris->first(fn ($r) => ($r->jenis instanceof JenisUnit ? $r->jenis->value : $r->jenis) === $jenis->value);
            $perJenis[$jenis->value] = ['total' => (int) ($b->total ?? 0), 'aktif' => (int) ($b->aktif ?? 0)];
        }

        return [
            'aktif' => array_sum(array_column($perJenis, 'aktif')),
            'total' => array_sum(array_column($perJenis, 'total')),
            'perJenis' => $perJenis,
        ];
    }
}
