<?php

namespace App\Http\Controllers\Api\Pengadaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pemasok\ListPemasokRequest;
use App\Http\Requests\Pemasok\MappingRequest;
use App\Http\Requests\Pemasok\PemasokRequest;
use App\Http\Requests\Pemasok\StatusPemasokRequest;
use App\Http\Resources\Pemasok\MappingResource;
use App\Http\Resources\Pemasok\PemasokResource;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Pengadaan\MappingProdukPemasokService;
use App\Services\Pengadaan\PemasokService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Logistik & Pengadaan > Pembelian & Pengadaan > Pemasok & Mapping. */
class PemasokController extends Controller
{
    public function __construct(
        private readonly PemasokService $pemasok,
        private readonly MappingProdukPemasokService $mapping,
    ) {}

    /** GET /pemasok?search=&status=&sort=&dir=&page=&perPage= -> { data, meta, ringkasan, bisaKelola } */
    public function index(ListPemasokRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Supplier::class);
        $p = $this->pemasok->list($request->filter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => PemasokResource::collection($p->items()),
            'meta' => $this->meta($p),
            'ringkasan' => $this->pemasok->ringkasan(),
            'bisaKelola' => $request->user()->can('manage', Supplier::class),
        ]);
    }

    /** GET /pemasok/opsi -> { pemasok: [{id, kode, nama, status}], jenis: [{value, label}] } */
    public function opsi(): JsonResponse
    {
        Gate::authorize('viewAny', Supplier::class);

        return response()->json($this->pemasok->opsi());
    }

    /** POST /pemasok -> item (201) */
    public function store(PemasokRequest $request): JsonResponse
    {
        Gate::authorize('manage', Supplier::class);

        return (new PemasokResource($this->pemasok->create($request->kolom(), $request->user()?->id)))->response()->setStatusCode(201);
    }

    /** PUT /pemasok/{pemasok} -> item */
    public function update(PemasokRequest $request, Supplier $pemasok): PemasokResource
    {
        Gate::authorize('manage', Supplier::class);

        return new PemasokResource($this->pemasok->update($pemasok, $request->kolom(), $request->user()?->id));
    }

    /** PATCH /pemasok/{pemasok}/status { status } -> item + mappingDinonaktifkan */
    public function status(StatusPemasokRequest $request, Supplier $pemasok): JsonResponse
    {
        Gate::authorize('manage', Supplier::class);
        [$pemasok, $jumlah] = $this->pemasok->setStatus($pemasok, $request->aktif(), $request->user()?->id);

        return response()->json([...(new PemasokResource($pemasok))->resolve($request), 'mappingDinonaktifkan' => $jumlah]);
    }

    // ---- Mapping Produk Pemasok ----

    /** GET /pemasok/mapping?search=&pemasokId=&status=&sort=&dir=&page=&perPage= -> { data, meta, ringkasan, bisaKelola } */
    public function mappingIndex(ListPemasokRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Supplier::class);
        $p = $this->mapping->list($request->filter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => MappingResource::collection($p->items()),
            'meta' => $this->meta($p),
            'ringkasan' => $this->mapping->ringkasan(),
            'bisaKelola' => $request->user()->can('manage', Supplier::class),
        ]);
    }

    /** GET /pemasok/mapping/produk?search= -> { data: [{id, kode, nama, kelas, satuan[]}] } (produk aktif, maks 20) */
    public function produk(Request $request): JsonResponse
    {
        Gate::authorize('manage', Supplier::class);
        $v = $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $this->mapping->produkOpsi(isset($v['search']) ? trim($v['search']) : null)]);
    }

    /** GET /pemasok/mapping/ekspor -> CSV (mengikuti filter daftar). */
    public function mappingEkspor(ListPemasokRequest $request): StreamedResponse
    {
        Gate::authorize('viewAny', Supplier::class);

        return $this->mapping->ekspor($request->filter());
    }

    /** POST /pemasok/mapping -> item (201) */
    public function mappingStore(MappingRequest $request): JsonResponse
    {
        Gate::authorize('manage', Supplier::class);

        return (new MappingResource($this->mapping->create($request->kolom(), $request->user()?->id)))->response()->setStatusCode(201);
    }

    /** PUT /pemasok/mapping/{mapping} -> item */
    public function mappingUpdate(MappingRequest $request, SupplierProduct $mapping): MappingResource
    {
        Gate::authorize('manage', Supplier::class);

        return new MappingResource($this->mapping->update($mapping, $request->kolom(), $request->user()?->id));
    }

    /** DELETE /pemasok/mapping/{mapping} -> { message } */
    public function mappingDestroy(Request $request, SupplierProduct $mapping): JsonResponse
    {
        Gate::authorize('manage', Supplier::class);
        $this->mapping->delete($mapping, $request->user()?->id);

        return response()->json(['message' => 'Mapping dihapus.']);
    }

    private function meta($p): array
    {
        return ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'totalData' => $p->total()];
    }
}
