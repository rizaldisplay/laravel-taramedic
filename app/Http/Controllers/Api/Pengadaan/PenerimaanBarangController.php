<?php

namespace App\Http\Controllers\Api\Pengadaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\PenerimaanBarang\BatalPenerimaanRequest;
use App\Http\Requests\PenerimaanBarang\ListPenerimaanRequest;
use App\Http\Requests\PenerimaanBarang\PenerimaanRequest;
use App\Http\Resources\PenerimaanBarang\PenerimaanResource;
use App\Models\GoodsReceipt;
use App\Services\Pengadaan\PenerimaanBarangService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Pembelian & Pengadaan > Penerimaan (barang masuk ke persediaan). */
class PenerimaanBarangController extends Controller
{
    public function __construct(private readonly PenerimaanBarangService $service) {}

    /** GET /penerimaan-barang -> { data, meta, ringkasan, bisaBuat } */
    public function index(ListPenerimaanRequest $request): JsonResponse
    {
        $p = $this->service->list($request->filter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => PenerimaanResource::collection($p->items())->resolve($request),
            'meta' => [
                'currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()),
                'perPage' => $p->perPage(), 'totalData' => $p->total(),
            ],
            'ringkasan' => $this->service->ringkasan(),
            'bisaBuat' => $request->user()->can('create', GoodsReceipt::class),
        ]);
    }

    /** GET /penerimaan-barang/opsi -> { pemasok, gudang, poSiap } */
    public function opsi(): JsonResponse
    {
        Gate::authorize('create', GoodsReceipt::class);

        return response()->json($this->service->opsi());
    }

    /** GET /penerimaan-barang/produk?search= -> [{id, kode, nama, kelas, satuan[]}] (pembelian tanpa PO) */
    public function produk(Request $request): JsonResponse
    {
        Gate::authorize('create', GoodsReceipt::class);
        $v = $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $this->service->produk(isset($v['search']) ? trim($v['search']) : null)]);
    }

    /** POST /penerimaan-barang -> item (201) */
    public function store(PenerimaanRequest $request): JsonResponse
    {
        $gr = $this->service->create($request->kolom(), $request->user(), $request->posting());

        return (new PenerimaanResource($gr))->response()->setStatusCode(201);
    }

    /** PUT /penerimaan-barang/{penerimaan} -> item (draft) */
    public function update(PenerimaanRequest $request, GoodsReceipt $penerimaan): PenerimaanResource
    {
        Gate::authorize('manage', $penerimaan);

        return new PenerimaanResource($this->service->update($penerimaan, $request->kolom(), $request->user()));
    }

    /** POST /penerimaan-barang/{penerimaan}/posting -> item */
    public function posting(Request $request, GoodsReceipt $penerimaan): PenerimaanResource
    {
        Gate::authorize('post', $penerimaan);

        return new PenerimaanResource($this->service->posting($penerimaan, $request->user()));
    }

    /** POST /penerimaan-barang/{penerimaan}/batalkan {alasan} -> item */
    public function batalkan(BatalPenerimaanRequest $request, GoodsReceipt $penerimaan): PenerimaanResource
    {
        Gate::authorize('manage', $penerimaan);

        return new PenerimaanResource($this->service->batalkan($penerimaan, $request->user(), $request->alasan()));
    }
}
