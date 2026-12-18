<?php

namespace App\Http\Controllers\Api\Persediaan;

use App\Enums\Persediaan\TipeGudang;
use App\Http\Controllers\Controller;
use App\Http\Requests\Gudang\GudangRequest;
use App\Http\Requests\Gudang\ListGudangRequest;
use App\Http\Requests\Gudang\StatusGudangRequest;
use App\Http\Resources\Gudang\GudangResource;
use App\Models\Warehouse;
use App\Services\Persediaan\GudangService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Persediaan > Gudang. */
class GudangController extends Controller
{
    public function __construct(private readonly GudangService $gudang) {}

    /** GET /gudang?search=&status=&page=&perPage= -> { data, meta, ringkasan, tipe[], bisaKelola } */
    public function index(ListGudangRequest $request): JsonResponse
    {
        $p = $this->gudang->list($request->filter(), $request->pageNumber(), $request->perPage());
        $dipakai = $this->gudang->namaDipakai(collect($p->items())->pluck('nama')->all());

        return response()->json([
            'data' => collect($p->items())->map(fn (Warehouse $g) => (new GudangResource($g, $dipakai))->resolve($request))->all(),
            'meta' => ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'totalData' => $p->total()],
            'ringkasan' => $this->gudang->ringkasan(),
            'tipe' => TipeGudang::opsi(),
            'bisaKelola' => $request->user()->can('manage', Warehouse::class),
        ]);
    }

    /** POST /gudang -> item (201) */
    public function store(GudangRequest $request): JsonResponse
    {
        $g = $this->gudang->create($request->kolom(), $request->user()?->id);

        return (new GudangResource($g, []))->response()->setStatusCode(201);
    }

    /** PUT /gudang/{gudang} -> item */
    public function update(GudangRequest $request, Warehouse $gudang): GudangResource
    {
        $g = $this->gudang->update($gudang, $request->kolom(), $request->user()?->id);

        return new GudangResource($g, $this->gudang->namaDipakai([$g->nama]));
    }

    /** PATCH /gudang/{gudang}/status { status } -> item */
    public function status(StatusGudangRequest $request, Warehouse $gudang): GudangResource
    {
        $g = $this->gudang->setStatus($gudang, $request->aktif(), $request->user()?->id);

        return new GudangResource($g, $this->gudang->namaDipakai([$g->nama]));
    }

    /** DELETE /gudang/{gudang} -> { message } (hanya gudang yang belum pernah dipakai). */
    public function destroy(Request $request, Warehouse $gudang): JsonResponse
    {
        Gate::authorize('manage', Warehouse::class);
        $this->gudang->delete($gudang, $request->user()?->id);

        return response()->json(['message' => 'Gudang dihapus permanen.']);
    }
}
