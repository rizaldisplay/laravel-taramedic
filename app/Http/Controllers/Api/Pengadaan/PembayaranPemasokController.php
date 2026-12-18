<?php

namespace App\Http\Controllers\Api\Pengadaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\PembayaranPemasok\ListPembayaranRequest;
use App\Http\Requests\PembayaranPemasok\PembayaranRequest;
use App\Http\Resources\PembayaranPemasok\PembayaranResource;
use App\Models\SupplierPayment;
use App\Services\Pengadaan\PembayaranPemasokService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Logistik & Pengadaan > Pembelian & Pengadaan > Pembayaran (alokasi pembayaran ke faktur pemasok).
 * Keputusan diambil di Pusat Persetujuan (/approvals), jenis pembayaran_pemasok.
 */
class PembayaranPemasokController extends Controller
{
    public function __construct(private readonly PembayaranPemasokService $service) {}

    /** GET /pembayaran-pemasok -> { data, meta, ringkasan, bisaBuat } */
    public function index(ListPembayaranRequest $request): JsonResponse
    {
        $p = $this->service->list($request->filter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => PembayaranResource::collection($p->items())->resolve($request),
            'meta' => [
                'currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()),
                'perPage' => $p->perPage(), 'totalData' => $p->total(),
            ],
            'ringkasan' => $this->service->ringkasan(),
            'bisaBuat' => $request->user()->can('create', SupplierPayment::class),
        ]);
    }

    /** GET /pembayaran-pemasok/opsi -> { pemasok, metodeBayar, alurPersetujuanAktif } */
    public function opsi(): JsonResponse
    {
        Gate::authorize('create', SupplierPayment::class);

        return response()->json($this->service->opsi());
    }

    /** POST /pembayaran-pemasok -> item (201) */
    public function store(PembayaranRequest $request): JsonResponse
    {
        $pembayaran = $this->service->create($request->kolom(), $request->user(), $request->ajukan());

        return (new PembayaranResource($pembayaran))->response()->setStatusCode(201);
    }

    /** PUT /pembayaran-pemasok/{pembayaran} -> item (draft) */
    public function update(PembayaranRequest $request, SupplierPayment $pembayaran): PembayaranResource
    {
        Gate::authorize('manage', $pembayaran);

        return new PembayaranResource($this->service->update($pembayaran, $request->kolom(), $request->user()));
    }

    /** POST /pembayaran-pemasok/{pembayaran}/ajukan {catatan?} -> item */
    public function ajukan(Request $request, SupplierPayment $pembayaran): PembayaranResource
    {
        Gate::authorize('manage', $pembayaran);

        return new PembayaranResource($this->service->ajukan($pembayaran, $request->user(), $this->catatan($request)));
    }

    /** POST /pembayaran-pemasok/{pembayaran}/tarik {catatan?} -> item */
    public function tarik(Request $request, SupplierPayment $pembayaran): PembayaranResource
    {
        Gate::authorize('manage', $pembayaran);

        return new PembayaranResource($this->service->tarik($pembayaran, $request->user(), $this->catatan($request)));
    }

    /** POST /pembayaran-pemasok/{pembayaran}/batalkan {alasan?} -> item (draft) */
    public function batalkan(Request $request, SupplierPayment $pembayaran): PembayaranResource
    {
        Gate::authorize('manage', $pembayaran);
        $v = $request->validate(['alasan' => ['nullable', 'string', 'max:500']]);
        $alasan = isset($v['alasan']) && trim($v['alasan']) !== '' ? trim($v['alasan']) : null;

        return new PembayaranResource($this->service->batalkan($pembayaran, $request->user(), $alasan));
    }

    private function catatan(Request $request): ?string
    {
        $v = $request->validate(['catatan' => ['nullable', 'string', 'max:500']]);

        return isset($v['catatan']) && trim($v['catatan']) !== '' ? trim($v['catatan']) : null;
    }
}
