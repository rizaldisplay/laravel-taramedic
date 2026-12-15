<?php

namespace App\Http\Controllers\Api\Pengadaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\PermintaanPengadaan\CatatanPermintaanRequest;
use App\Http\Requests\PesananPembelian\ListPesananRequest;
use App\Http\Requests\PesananPembelian\PesananRequest;
use App\Http\Requests\PesananPembelian\TutupPesananRequest;
use App\Http\Resources\PesananPembelian\PesananResource;
use App\Models\PurchaseOrder;
use App\Services\Pengadaan\PesananPembelianService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Pembelian & Pengadaan > Pesanan Pembelian (PO). */
class PesananPembelianController extends Controller
{
    public function __construct(private readonly PesananPembelianService $service) {}

    /** GET /pesanan-pembelian -> { data, meta, ringkasan, bisaBuat } */
    public function index(ListPesananRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', PurchaseOrder::class);
        $p = $this->service->list($request->filter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => PesananResource::collection($p->items())->resolve($request),
            'meta' => [
                'currentPage' => $p->currentPage(), 'lastPage' => $p->lastPage(),
                'perPage' => $p->perPage(), 'totalData' => $p->total(),
            ],
            'ringkasan' => $this->service->ringkasan(),
            'bisaBuat' => $request->user()->can('create', PurchaseOrder::class),
        ]);
    }

    /** GET /pesanan-pembelian/opsi -> { status, pemasok, gudang, permintaanSiap, alurPersetujuanAktif } */
    public function opsi(): JsonResponse
    {
        Gate::authorize('create', PurchaseOrder::class);

        return response()->json($this->service->opsi());
    }

    /** GET /pesanan-pembelian/produk?search=&pemasokId= -> [{id, kode, nama, kelas, satuan[], harga{satuan: harga}}] */
    public function produk(Request $request): JsonResponse
    {
        Gate::authorize('create', PurchaseOrder::class);
        $v = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'pemasokId' => ['nullable', 'integer']]);

        return response()->json(['data' => $this->service->produk(
            isset($v['search']) ? trim($v['search']) : null,
            isset($v['pemasokId']) ? (int) $v['pemasokId'] : null,
        )]);
    }

    /** POST /pesanan-pembelian -> item (201) */
    public function store(PesananRequest $request): JsonResponse
    {
        Gate::authorize('create', PurchaseOrder::class);
        $po = $this->service->create($request->kolom(), $request->user(), $request->ajukan());

        return (new PesananResource($po))->response()->setStatusCode(201);
    }

    /** PUT /pesanan-pembelian/{pesanan} -> item (draf milik sendiri) */
    public function update(PesananRequest $request, PurchaseOrder $pesanan): PesananResource
    {
        Gate::authorize('manage', $pesanan);

        return new PesananResource($this->service->update($pesanan, $request->kolom(), $request->user()));
    }

    /** DELETE /pesanan-pembelian/{pesanan} (draf milik sendiri) */
    public function destroy(Request $request, PurchaseOrder $pesanan): JsonResponse
    {
        Gate::authorize('manage', $pesanan);
        $this->service->delete($pesanan, $request->user());

        return response()->json(['message' => "Draf {$pesanan->nomor} dihapus."]);
    }

    /** POST /pesanan-pembelian/{pesanan}/ajukan {catatan?} -> item */
    public function ajukan(CatatanPermintaanRequest $request, PurchaseOrder $pesanan): PesananResource
    {
        Gate::authorize('manage', $pesanan);

        return new PesananResource($this->service->ajukan($pesanan, $request->user(), $request->catatan()));
    }

    /** POST /pesanan-pembelian/{pesanan}/tarik {catatan?} -> item */
    public function tarik(CatatanPermintaanRequest $request, PurchaseOrder $pesanan): PesananResource
    {
        Gate::authorize('manage', $pesanan);

        return new PesananResource($this->service->tarik($pesanan, $request->user(), $request->catatan()));
    }

    /** POST /pesanan-pembelian/{pesanan}/tutup {alasan} -> item */
    public function tutup(TutupPesananRequest $request, PurchaseOrder $pesanan): PesananResource
    {
        Gate::authorize('close', $pesanan);

        return new PesananResource($this->service->tutup($pesanan, $request->user(), trim($request->validated('alasan'))));
    }
}
