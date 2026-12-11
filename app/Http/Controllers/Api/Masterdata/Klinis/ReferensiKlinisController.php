<?php

namespace App\Http\Controllers\Api\Masterdata\Klinis;

use App\Enums\Klinis\KelompokReferensiKlinis;
use App\Http\Controllers\Controller;
use App\Http\Requests\Klinis\ListReferensiKlinisRequest;
use App\Http\Resources\Klinis\ReferensiKlinisResource;
use App\Models\ClinicalReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** Referensi klinis sistem: hanya-baca (dikelola ReferensiKlinisSeeder). */
class ReferensiKlinisController extends Controller
{
    private const CARI = [
        'LOWER(nama) LIKE ?', 'LOWER(kode) LIKE ?', 'LOWER(deskripsi) LIKE ?', 'LOWER(satuan) LIKE ?',
        'LOWER(tampilan) LIKE ?', 'LOWER(kode_standar) LIKE ?', 'LOWER(display_standar) LIKE ?',
    ];

    /** GET /master-referensi-klinis?q=&kelompok=&urut=nama|kelompok|kode&arah=&page=&limit= */
    public function index(ListReferensiKlinisRequest $request): JsonResponse
    {
        $f = $request->filters();
        $arah = $f['arah'] === 'desc' ? 'desc' : 'asc';
        $kolom = ['nama' => 'nama', 'kelompok' => 'kelompok', 'kode' => 'kode'][$f['urut']] ?? 'nama';

        $p = ClinicalReference::query()
            ->when($f['q'] !== '', function (Builder $q) use ($f) {
                $like = '%'.addcslashes(mb_strtolower($f['q']), '%_\\').'%';
                $q->where(function (Builder $w) use ($like) {
                    foreach (self::CARI as $sql) {
                        $w->orWhereRaw($sql, [$like]);
                    }
                });
            })
            ->when($f['kelompok'], fn (Builder $q, string $k) => $q->where('kelompok', $k))
            ->orderBy($kolom, $arah)
            ->when($kolom === 'kelompok', fn (Builder $q) => $q->orderBy('urutan'))
            ->orderBy('nama')
            ->paginate($request->perPage(), ['*'], 'page', $request->pageNumber());

        return response()->json([
            'data' => ReferensiKlinisResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
        ]);
    }

    /** GET /master-referensi-klinis/kelompok -> opsi filter + jumlah per kelompok */
    public function kelompok(): JsonResponse
    {
        Gate::authorize('viewAny', ClinicalReference::class);
        $jumlah = ClinicalReference::query()->selectRaw('kelompok, COUNT(*) as n')->groupBy('kelompok')
            ->pluck('n', 'kelompok');

        return response()->json(['data' => collect(KelompokReferensiKlinis::cases())->map(fn (KelompokReferensiKlinis $k) => [
            'kode' => $k->value,
            'label' => $k->label(),
            'standar' => $k->namaSistem(),
            'pemakaian' => $k->pemakaian(),
            'jumlah' => (int) ($jumlah[$k->value] ?? 0),
        ])->sortBy('label')->values()]);
    }
}
