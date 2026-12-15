<?php

namespace App\Http\Controllers\Api\Masterdata\Farmasi;

use App\Enums\Farmasi\StatusTarifFarmasi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Farmasi\ImportFarmasiRequest;
use App\Http\Requests\Farmasi\ListMasterFarmasiRequest;
use App\Http\Requests\Farmasi\SaveTarifFarmasiRequest;
use App\Http\Resources\Farmasi\RiwayatTarifFarmasiResource;
use App\Http\Resources\Farmasi\TarifFarmasiResource;
use App\Models\DrugPrice;
use App\Models\PharmacyReference;
use App\Services\AuditLogService;
use App\Services\Farmasi\ImporEksporFarmasiService;
use App\Services\Farmasi\TarifFarmasiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TarifFarmasiController extends Controller
{
    public function __construct(private readonly TarifFarmasiService $service) {}

    /** GET /master-farmasi/tarif?q=&penjamin=&status=&page=&limit= */
    public function index(ListMasterFarmasiRequest $request): JsonResponse
    {
        $p = $this->service->list($request->term(), [
            'penjamin' => $request->validated('penjamin'),
            'status' => $request->validated('status'),
        ], $request->pageNumber(), $request->perPage());

        return response()->json(['data' => TarifFarmasiResource::collection($p->items()), 'meta' => ReferensiFarmasiController::meta($p)]);
    }

    /** GET /master-farmasi/tarif/riwayat?q=&jenisPerubahan=&page=&limit= */
    public function riwayat(ListMasterFarmasiRequest $request): JsonResponse
    {
        $p = $this->service->riwayat($request->term(), $request->validated('jenisPerubahan'), $request->pageNumber(), $request->perPage());

        return response()->json(['data' => RiwayatTarifFarmasiResource::collection($p->items()), 'meta' => ReferensiFarmasiController::meta($p)]);
    }

    /** POST /master-farmasi/tarif */
    public function store(SaveTarifFarmasiRequest $request): JsonResponse
    {
        $tarif = $this->service->buat($request->toAttributes(), $request->status(), $request->user()?->id);

        return response()->json(['message' => 'Tarif berhasil ditambahkan.', 'data' => new TarifFarmasiResource($tarif)], 201);
    }

    /** PUT /master-farmasi/tarif/{tarif} */
    public function update(SaveTarifFarmasiRequest $request, DrugPrice $tarif): JsonResponse
    {
        $tarif = $this->service->ubah($tarif, $request->toAttributes(), $request->status(), $request->user()?->id);

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new TarifFarmasiResource($tarif)]);
    }

    /** PATCH /master-farmasi/tarif/{tarif}/status { status: Aktif|Nonaktif|Diarsipkan } */
    public function status(Request $request, DrugPrice $tarif): JsonResponse
    {
        Gate::authorize('manage', PharmacyReference::class);
        $status = StatusTarifFarmasi::from($request->validate(['status' => ['required', Rule::enum(StatusTarifFarmasi::class)]])['status']);
        $tarif = $this->service->status($tarif, $status, $request->user()?->id);

        return response()->json(['message' => 'Status tarif: '.$status->value.'.', 'data' => new TarifFarmasiResource($tarif)]);
    }

    /** POST /master-farmasi/tarif/import { rows: [...] } maks 500 baris */
    public function import(ImportFarmasiRequest $request, ImporEksporFarmasiService $impor): JsonResponse
    {
        return response()->json([
            'message' => 'Impor selesai.',
            'data' => $impor->imporTarif($request->rows(), $request->user()?->id),
        ]);
    }

    /** GET /master-farmasi/tarif/ekspor?q=&penjamin=&status= -> CSV, kolom = template impor */
    public function ekspor(ListMasterFarmasiRequest $request, ImporEksporFarmasiService $ekspor): StreamedResponse
    {
        AuditLogService::record($request->user()?->id, 'farmasi.tarif.export', 'Ekspor CSV tarif obat', null, []);

        return $ekspor->eksporTarif([
            'q' => $request->term(),
            'penjamin' => $request->validated('penjamin'),
            'status' => $request->validated('status'),
        ]);
    }
}
