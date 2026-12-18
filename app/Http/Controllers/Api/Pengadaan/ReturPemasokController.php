<?php

namespace App\Http\Controllers\Api\Pengadaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\PermintaanPengadaan\CatatanPermintaanRequest;
use App\Http\Requests\ReturPemasok\ListReturRequest;
use App\Http\Requests\ReturPemasok\ReturRequest;
use App\Http\Resources\ReturPemasok\ReturResource;
use App\Models\SupplierReturn;
use App\Services\Pengadaan\ReturPemasokService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Pembelian & Pengadaan > Retur Pemasok. Persetujuan lewat Pusat Persetujuan (/approvals). */
class ReturPemasokController extends Controller
{
    public function __construct(private readonly ReturPemasokService $service) {}

    /** GET /retur-pemasok -> { data, meta, ringkasan, bisaBuat } */
    public function index(ListReturRequest $request): JsonResponse
    {
        $p = $this->service->list($request->filter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => ReturResource::collection($p->items())->resolve($request),
            'meta' => [
                'currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()),
                'perPage' => $p->perPage(), 'totalData' => $p->total(),
            ],
            'ringkasan' => $this->service->ringkasan(),
            'bisaBuat' => $request->user()->can('create', SupplierReturn::class),
        ]);
    }

    /** GET /retur-pemasok/opsi -> { grSiap, alurPersetujuanAktif } */
    public function opsi(): JsonResponse
    {
        Gate::authorize('create', SupplierReturn::class);

        return response()->json($this->service->opsi());
    }

    /** POST /retur-pemasok -> item (201) */
    public function store(ReturRequest $request): JsonResponse
    {
        $retur = $this->service->create($request->kolom(), $request->user(), $request->ajukan());

        return (new ReturResource($retur))->response()->setStatusCode(201);
    }

    /** PUT /retur-pemasok/{retur} -> item (draft milik sendiri) */
    public function update(ReturRequest $request, SupplierReturn $retur): ReturResource
    {
        Gate::authorize('manage', $retur);

        return new ReturResource($this->service->update($retur, $request->kolom(), $request->user()));
    }

    /** DELETE /retur-pemasok/{retur} (draft milik sendiri) */
    public function destroy(Request $request, SupplierReturn $retur): JsonResponse
    {
        Gate::authorize('manage', $retur);
        $this->service->delete($retur, $request->user());

        return response()->json(['message' => "Draft {$retur->nomor} dihapus."]);
    }

    /** POST /retur-pemasok/{retur}/ajukan {catatan?} -> item */
    public function ajukan(CatatanPermintaanRequest $request, SupplierReturn $retur): ReturResource
    {
        Gate::authorize('manage', $retur);

        return new ReturResource($this->service->ajukan($retur, $request->user(), $request->catatan()));
    }

    /** POST /retur-pemasok/{retur}/tarik {catatan?} -> item */
    public function tarik(CatatanPermintaanRequest $request, SupplierReturn $retur): ReturResource
    {
        Gate::authorize('manage', $retur);

        return new ReturResource($this->service->tarik($retur, $request->user(), $request->catatan()));
    }
}
