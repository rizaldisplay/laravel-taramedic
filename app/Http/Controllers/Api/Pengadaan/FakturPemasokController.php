<?php

namespace App\Http\Controllers\Api\Pengadaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\FakturPemasok\BatalFakturRequest;
use App\Http\Requests\FakturPemasok\FakturRequest;
use App\Http\Requests\FakturPemasok\ListFakturRequest;
use App\Http\Resources\FakturPemasok\FakturResource;
use App\Models\SupplierInvoice;
use App\Services\Pengadaan\FakturPemasokService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Pembelian & Pengadaan > Faktur Pemasok (utang atas barang diterima). Pembayaran lewat PembayaranPemasokController. */
class FakturPemasokController extends Controller
{
    public function __construct(private readonly FakturPemasokService $service) {}

    /** GET /faktur-pemasok -> { data, meta, ringkasan, bisaBuat } */
    public function index(ListFakturRequest $request): JsonResponse
    {
        $p = $this->service->list($request->filter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => FakturResource::collection($p->items())->resolve($request),
            'meta' => [
                'currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()),
                'perPage' => $p->perPage(), 'totalData' => $p->total(),
            ],
            'ringkasan' => $this->service->ringkasan(),
            'bisaBuat' => $request->user()->can('create', SupplierInvoice::class),
        ]);
    }

    /** GET /faktur-pemasok/opsi -> { grSiap } */
    public function opsi(): JsonResponse
    {
        Gate::authorize('create', SupplierInvoice::class);

        return response()->json($this->service->opsi());
    }

    /** POST /faktur-pemasok -> item (201) */
    public function store(FakturRequest $request): JsonResponse
    {
        $faktur = $this->service->create($request->kolom(), $request->user(), $request->posting());

        return (new FakturResource($faktur))->response()->setStatusCode(201);
    }

    /** PUT /faktur-pemasok/{faktur} -> item (draft) */
    public function update(FakturRequest $request, SupplierInvoice $faktur): FakturResource
    {
        Gate::authorize('manage', $faktur);

        return new FakturResource($this->service->update($faktur, $request->kolom(), $request->user()));
    }

    /** DELETE /faktur-pemasok/{faktur} (draft saja) */
    public function destroy(Request $request, SupplierInvoice $faktur): JsonResponse
    {
        Gate::authorize('manage', $faktur);
        $this->service->delete($faktur, $request->user());

        return response()->json(['message' => 'Draft faktur dihapus.']);
    }

    /** POST /faktur-pemasok/{faktur}/posting -> item */
    public function posting(Request $request, SupplierInvoice $faktur): FakturResource
    {
        Gate::authorize('post', $faktur);

        return new FakturResource($this->service->posting($faktur, $request->user()));
    }

    /** POST /faktur-pemasok/{faktur}/batalkan {alasan} -> item */
    public function batalkan(BatalFakturRequest $request, SupplierInvoice $faktur): FakturResource
    {
        Gate::authorize('manage', $faktur);

        return new FakturResource($this->service->batalkan($faktur, $request->user(), $request->alasan()));
    }
}
