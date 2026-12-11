<?php

namespace App\Http\Controllers\Api\Masterdata\Farmasi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Farmasi\ListMasterFarmasiRequest;
use App\Http\Requests\Farmasi\SaveProdusenRequest;
use App\Http\Resources\Farmasi\ProdusenResource;
use App\Models\PharmacyManufacturer;
use App\Services\Farmasi\MasterFarmasiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ProdusenFarmasiController extends Controller
{
    public function __construct(private readonly MasterFarmasiService $service) {}

    /** GET /master-farmasi/produsen?q=&status=&page=&limit= */
    public function index(ListMasterFarmasiRequest $request): JsonResponse
    {
        $p = $this->service->listProdusen($request->term(), ['status' => $request->validated('status')], $request->pageNumber(), $request->perPage());

        return response()->json(['data' => ProdusenResource::collection($p->items()), 'meta' => ReferensiFarmasiController::meta($p)]);
    }

    /** POST /master-farmasi/produsen (kode MFR-xxxxxx otomatis) */
    public function store(SaveProdusenRequest $request): JsonResponse
    {
        $mfr = $this->service->simpanProdusen(null, $request->toAttributes(), null, $request->user()?->id);

        return response()->json(['message' => 'Produsen berhasil ditambahkan.', 'data' => new ProdusenResource($mfr)], 201);
    }

    /** PUT /master-farmasi/produsen/{produsen} */
    public function update(SaveProdusenRequest $request, PharmacyManufacturer $produsen): JsonResponse
    {
        $aktif = $request->validated('aktif');
        $mfr = $this->service->simpanProdusen($produsen, $request->toAttributes(), $aktif === null ? null : (bool) $aktif, $request->user()?->id);

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new ProdusenResource($mfr)]);
    }

    /** PATCH /master-farmasi/produsen/{produsen}/status { aktif } */
    public function status(Request $request, PharmacyManufacturer $produsen): JsonResponse
    {
        Gate::authorize('manage', PharmacyManufacturer::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $mfr = $this->service->statusProdusen($produsen, $aktif, $request->user()?->id);

        return response()->json(['message' => $aktif ? 'Produsen diaktifkan.' : 'Produsen dinonaktifkan.', 'data' => new ProdusenResource($mfr)]);
    }
}
