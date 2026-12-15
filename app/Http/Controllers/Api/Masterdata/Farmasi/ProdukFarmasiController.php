<?php

namespace App\Http\Controllers\Api\Masterdata\Farmasi;

use App\Enums\Farmasi\KelasProduk;
use App\Http\Controllers\Controller;
use App\Http\Requests\Farmasi\ImportFarmasiRequest;
use App\Http\Requests\Farmasi\ListMasterFarmasiRequest;
use App\Http\Requests\Farmasi\SaveKemasanRequest;
use App\Http\Requests\Farmasi\SaveProdukFarmasiRequest;
use App\Http\Resources\Farmasi\ProdukFarmasiResource;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\PharmacyReference;
use App\Services\AuditLogService;
use App\Services\Farmasi\ImporEksporFarmasiService;
use App\Services\Farmasi\ProdukFarmasiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProdukFarmasiController extends Controller
{
    public function __construct(private readonly ProdukFarmasiService $service) {}

    /** GET /master-farmasi/produk?q=&kelas=&status=&page=&limit= */
    public function index(ListMasterFarmasiRequest $request): JsonResponse
    {
        $p = $this->service->list($request->term(), [
            'kelas' => $request->validated('kelas'),
            'status' => $request->validated('status'),
        ], $request->pageNumber(), $request->perPage());

        return response()->json(['data' => ProdukFarmasiResource::collection($p->items()), 'meta' => ReferensiFarmasiController::meta($p)]);
    }

    /** POST /master-farmasi/produk */
    public function store(SaveProdukFarmasiRequest $request): JsonResponse
    {
        $produk = $this->service->simpan(null, $request->toAttributes(), $request->kodeLokal(), $request->produsenId(), $request->user()?->id);

        return response()->json(['message' => 'Produk berhasil ditambahkan.', 'data' => new ProdukFarmasiResource($produk)], 201);
    }

    /** PUT /master-farmasi/produk/{produk} */
    public function update(SaveProdukFarmasiRequest $request, DrugProduct $produk): JsonResponse
    {
        $produk = $this->service->simpan($produk, $request->toAttributes(), $request->kodeLokal(), $request->produsenId(), $request->user()?->id);

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new ProdukFarmasiResource($produk)]);
    }

    /** PATCH /master-farmasi/produk/{produk}/status { aktif } (false = diarsipkan) */
    public function status(Request $request, DrugProduct $produk): JsonResponse
    {
        Gate::authorize('manage', PharmacyReference::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $produk = $this->service->status($produk, $aktif, $request->user()?->id);

        return response()->json(['message' => $aktif ? 'Produk diaktifkan.' : 'Produk diarsipkan.', 'data' => new ProdukFarmasiResource($produk)]);
    }

    /** POST /master-farmasi/produk/{produk}/kemasan */
    public function kemasan(SaveKemasanRequest $request, DrugProduct $produk): JsonResponse
    {
        $produk = $this->service->tambahKemasan($produk, [
            'satuan' => $request->validated('satuan'),
            'kode' => $request->validated('kode'),
            'isi' => (int) $request->validated('isi'),
        ], $request->user()?->id);

        return response()->json(['message' => 'Konversi kemasan ditambahkan.', 'data' => new ProdukFarmasiResource($produk)], 201);
    }

    /** PATCH /master-farmasi/produk/{produk}/kemasan/{kemasan}/status { aktif } */
    public function statusKemasan(Request $request, DrugProduct $produk, DrugProductPackaging $kemasan): JsonResponse
    {
        Gate::authorize('manage', PharmacyReference::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $produk = $this->service->statusKemasan($produk, $kemasan, $aktif, $request->user()?->id);

        return response()->json(['message' => 'Status kemasan diperbarui.', 'data' => new ProdukFarmasiResource($produk)]);
    }

    /** GET /master-farmasi/produk/{produk}/satusehat -> kesiapan + pratinjau FHIR Medication */
    public function satusehat(Request $request, DrugProduct $produk): JsonResponse
    {
        Gate::authorize('viewAny', PharmacyReference::class);
        AuditLogService::record($request->user()?->id, 'farmasi.produk.satusehat.view', 'Pratinjau SATUSEHAT produk farmasi', null, ['id' => $produk->id]);

        return response()->json($this->service->satusehat($produk));
    }

    /** POST /master-farmasi/produk/import { kelas?, rows: [...] } maks 500 baris, upsert per kode lokal / KFA */
    public function import(ImportFarmasiRequest $request, ImporEksporFarmasiService $impor): JsonResponse
    {
        $kelas = KelasProduk::tryFrom((string) $request->validated('kelas')) ?? KelasProduk::Obat;

        return response()->json([
            'message' => 'Impor selesai.',
            'data' => $impor->imporProduk($request->rows(), $kelas, $request->user()?->id),
        ]);
    }

    /** GET /master-farmasi/produk/ekspor?q=&kelas=&kelompok=obat|bmhp&status= -> CSV, kolom = template impor */
    public function ekspor(ListMasterFarmasiRequest $request, ImporEksporFarmasiService $ekspor): StreamedResponse
    {
        AuditLogService::record($request->user()?->id, 'farmasi.produk.export', 'Ekspor CSV produk farmasi', null,
            ['kelompok' => $request->validated('kelompok')]);

        return $ekspor->eksporProduk([
            'q' => $request->term(),
            'kelas' => $request->validated('kelas'),
            'kelompok' => $request->validated('kelompok'),
            'status' => $request->validated('status'),
        ]);
    }
}
