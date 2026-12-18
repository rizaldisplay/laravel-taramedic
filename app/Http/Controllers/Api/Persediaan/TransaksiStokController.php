<?php

namespace App\Http\Controllers\Api\Persediaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\PermintaanPengadaan\CatatanPermintaanRequest;
use App\Http\Requests\TransaksiStok\ListTransaksiStokRequest;
use App\Http\Requests\TransaksiStok\TransaksiStokRequest;
use App\Http\Resources\TransaksiStok\DokumenStokResource;
use App\Models\StockDocument;
use App\Services\Persediaan\TransaksiStokService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Logistik & Pengadaan > Persediaan > Transaksi Stok dan Persetujuan Opname (daftar dokumen menunggu).
 * Keputusan opname/koreksi/pemusnahan diambil lewat Pusat Persetujuan (/approvals/{id}/decide).
 */
class TransaksiStokController extends Controller
{
    public function __construct(private readonly TransaksiStokService $service) {}

    /** GET /transaksi-stok -> { data, meta, ringkasan, bisaBuat } */
    public function index(ListTransaksiStokRequest $request): JsonResponse
    {
        $f = $request->filter();
        $p = $this->service->list($f, $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => DokumenStokResource::collection($p->items())->resolve($request),
            'meta' => $this->meta($p),
            'ringkasan' => $this->service->ringkasan($f['area']),
            // Hanya untuk antrean persetujuan (?persetujuan=1): jumlah menunggu per jenis/area.
            'ringkasanPersetujuan' => $f['persetujuan'] ? $this->service->ringkasanPersetujuan($f['area'], $f['search']) : null,
            'bisaBuat' => $request->user()->can('create', StockDocument::class),
        ]);
    }

    /** GET /transaksi-stok/opsi -> { gudang[], jenis[{value,label,butuhPersetujuan,alurAktif,wajibAlasan}], status[] } */
    public function opsi(): JsonResponse
    {
        Gate::authorize('viewAny', StockDocument::class);

        return response()->json($this->service->opsi());
    }

    /** GET /transaksi-stok/lot?gudang=&area=&search=&perPage= -> { data: lot[] } */
    public function lot(ListTransaksiStokRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->lot($request->teks('gudang'), $request->teks('area'), $request->teks('search'), $request->perPage(50))]);
    }

    /** GET /transaksi-stok/produk?area=&search= -> { data: produk[] } (saldo awal) */
    public function produk(ListTransaksiStokRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->produk($request->teks('area') ?? 'obat', $request->teks('search'))]);
    }

    /** GET /transaksi-stok/mutasi?area=&gudang=&search=&page=&perPage= -> { data, meta } */
    public function mutasi(ListTransaksiStokRequest $request): JsonResponse
    {
        [$p, $data] = $this->service->mutasi(
            ['area' => $request->teks('area'), 'gudang' => $request->teks('gudang'), 'search' => $request->teks('search')],
            $request->pageNumber(), $request->perPage(),
        );

        return response()->json(['data' => $data, 'meta' => $this->meta($p)]);
    }

    /** POST /transaksi-stok -> dokumen (201) */
    public function store(TransaksiStokRequest $request): JsonResponse
    {
        $dok = $this->service->create($request->kolom(), $request->user(), $request->proses());

        return (new DokumenStokResource($dok))->response()->setStatusCode(201);
    }

    /** PUT /transaksi-stok/{dokumen} -> dokumen (draft milik sendiri / pengelola) */
    public function update(TransaksiStokRequest $request, StockDocument $dokumen): DokumenStokResource
    {
        Gate::authorize('manage', $dokumen);

        return new DokumenStokResource($this->service->update($dokumen, $request->kolom(), $request->user()));
    }

    /** DELETE /transaksi-stok/{dokumen} (draft) */
    public function destroy(Request $request, StockDocument $dokumen): JsonResponse
    {
        Gate::authorize('manage', $dokumen);
        $this->service->delete($dokumen, $request->user());

        return response()->json(['message' => "Draft {$dokumen->nomor} dihapus."]);
    }

    /** POST /transaksi-stok/{dokumen}/proses {catatan?} -> dokumen (posting langsung atau ajukan persetujuan) */
    public function proses(CatatanPermintaanRequest $request, StockDocument $dokumen): DokumenStokResource
    {
        Gate::authorize('manage', $dokumen);

        return new DokumenStokResource($this->service->proses($dokumen, $request->user(), $request->catatan()));
    }

    /** POST /transaksi-stok/{dokumen}/tarik {catatan?} -> dokumen */
    public function tarik(CatatanPermintaanRequest $request, StockDocument $dokumen): DokumenStokResource
    {
        Gate::authorize('manage', $dokumen);

        return new DokumenStokResource($this->service->tarik($dokumen, $request->user(), $request->catatan()));
    }

    /** @return array{currentPage: int, lastPage: int, perPage: int, totalData: int} */
    private function meta(LengthAwarePaginator $p): array
    {
        return ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'totalData' => $p->total()];
    }
}
