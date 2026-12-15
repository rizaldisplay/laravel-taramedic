<?php

namespace App\Http\Controllers\Api\Pengadaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\PermintaanPengadaan\CatatanPermintaanRequest;
use App\Http\Requests\PermintaanPengadaan\ListPermintaanRequest;
use App\Http\Requests\PermintaanPengadaan\PermintaanRequest;
use App\Http\Resources\PermintaanPengadaan\PermintaanResource;
use App\Models\ProcurementRequest;
use App\Models\PurchaseOrder;
use App\Services\Pengadaan\PermintaanPengadaanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Pembelian & Pengadaan > Permintaan Pengadaan. */
class PermintaanPengadaanController extends Controller
{
    public function __construct(private readonly PermintaanPengadaanService $service) {}

    /** GET /permintaan-pengadaan -> { data, meta, ringkasan, bisaBuat } */
    public function index(ListPermintaanRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', ProcurementRequest::class);
        $p = $this->service->list($request->filter(), $request->pageNumber(), $request->perPage(), $request->user());

        return response()->json([
            'data' => PermintaanResource::collection($p->items())->resolve($request),
            'meta' => [
                'currentPage' => $p->currentPage(), 'lastPage' => $p->lastPage(),
                'perPage' => $p->perPage(), 'totalData' => $p->total(),
            ],
            'ringkasan' => $this->service->ringkasan(),
            'bisaBuat' => $request->user()->can('create', ProcurementRequest::class),
            'bisaBuatPo' => $request->user()->can('create', PurchaseOrder::class),
        ]);
    }

    /** GET /permintaan-pengadaan/opsi -> { prioritas, status, pemasok, gudang, alurPersetujuanAktif } */
    public function opsi(): JsonResponse
    {
        Gate::authorize('viewAny', ProcurementRequest::class);

        return response()->json($this->service->opsi());
    }

    /** GET /permintaan-pengadaan/produk?search= -> [{id, kode, nama, kelas, satuan[]}] (maks 20) */
    public function produk(Request $request): JsonResponse
    {
        Gate::authorize('create', ProcurementRequest::class);
        $v = $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $this->service->produk(isset($v['search']) ? trim($v['search']) : null)]);
    }

    /** POST /permintaan-pengadaan -> item (201) */
    public function store(PermintaanRequest $request): JsonResponse
    {
        Gate::authorize('create', ProcurementRequest::class);
        $pr = $this->service->create($request->kolom(), $request->user(), $request->ajukan(), null);

        return (new PermintaanResource($pr))->response()->setStatusCode(201);
    }

    /** PUT /permintaan-pengadaan/{permintaan} -> item (draf milik sendiri) */
    public function update(PermintaanRequest $request, ProcurementRequest $permintaan): PermintaanResource
    {
        Gate::authorize('manage', $permintaan);

        return new PermintaanResource($this->service->update($permintaan, $request->kolom(), $request->user()));
    }

    /** DELETE /permintaan-pengadaan/{permintaan} (draf milik sendiri) */
    public function destroy(Request $request, ProcurementRequest $permintaan): JsonResponse
    {
        Gate::authorize('manage', $permintaan);
        $this->service->delete($permintaan, $request->user());

        return response()->json(['message' => "Draf {$permintaan->nomor} dihapus."]);
    }

    /** POST /permintaan-pengadaan/{permintaan}/ajukan {catatan?} -> item */
    public function ajukan(CatatanPermintaanRequest $request, ProcurementRequest $permintaan): PermintaanResource
    {
        Gate::authorize('manage', $permintaan);

        return new PermintaanResource($this->service->ajukan($permintaan, $request->user(), $request->catatan()));
    }

    /** POST /permintaan-pengadaan/{permintaan}/tarik {catatan?} -> item */
    public function tarik(CatatanPermintaanRequest $request, ProcurementRequest $permintaan): PermintaanResource
    {
        Gate::authorize('manage', $permintaan);

        return new PermintaanResource($this->service->tarik($permintaan, $request->user(), $request->catatan()));
    }
}
