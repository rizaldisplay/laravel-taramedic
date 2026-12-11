<?php

namespace App\Http\Controllers\Api\Masterdata\Radiologi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Radiologi\ListMasterRadiologiRequest;
use App\Http\Requests\Radiologi\SavePemeriksaanRequest;
use App\Http\Resources\Radiologi\PemeriksaanRadiologiResource;
use App\Models\RadiologyExam;
use App\Services\Radiologi\MasterRadiologiService;
use App\Support\Fhir\RadiologyExamFhirMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PemeriksaanRadiologiController extends Controller
{
    public function __construct(private readonly MasterRadiologiService $service) {}

    /** GET /master-radiologi/pemeriksaan?q=&status=&satusehat=&modalitasId=&kategoriId=&page=&limit= */
    public function index(ListMasterRadiologiRequest $request): JsonResponse
    {
        $p = $this->service->listPemeriksaan($request->term(), [
            'status' => $request->validated('status'),
            'satusehat' => $request->validated('satusehat'),
            'modalitasId' => $request->validated('modalitasId') ? (int) $request->validated('modalitasId') : null,
            'kategoriId' => $request->validated('kategoriId') ? (int) $request->validated('kategoriId') : null,
        ], $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => PemeriksaanRadiologiResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
        ]);
    }

    /** POST /master-radiologi/pemeriksaan */
    public function store(SavePemeriksaanRequest $request): JsonResponse
    {
        $exam = $this->service->simpanPemeriksaan(null, $request->toAttributes(), $request->user()?->id, $request->aktif());

        return response()->json(['message' => 'Pemeriksaan berhasil ditambahkan.', 'data' => new PemeriksaanRadiologiResource($exam)], 201);
    }

    /** PUT /master-radiologi/pemeriksaan/{pemeriksaan} */
    public function update(SavePemeriksaanRequest $request, RadiologyExam $pemeriksaan): JsonResponse
    {
        $exam = $this->service->simpanPemeriksaan($pemeriksaan, $request->toAttributes(), $request->user()?->id, $request->aktif());

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new PemeriksaanRadiologiResource($exam)]);
    }

    /** PATCH /master-radiologi/pemeriksaan/{pemeriksaan}/status { aktif } */
    public function status(Request $request, RadiologyExam $pemeriksaan): JsonResponse
    {
        Gate::authorize('manage', RadiologyExam::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];

        $exam = $this->service->statusPemeriksaan($pemeriksaan->load(MasterRadiologiService::EXAM_RELATIONS), $aktif, $request->user()?->id);

        return response()->json([
            'message' => $aktif ? 'Pemeriksaan diaktifkan.' : 'Pemeriksaan dinonaktifkan.',
            'data' => new PemeriksaanRadiologiResource($exam),
        ]);
    }

    /** GET /master-radiologi/pemeriksaan/{pemeriksaan}/satusehat -> kesiapan + template FHIR */
    public function satusehat(RadiologyExam $pemeriksaan, RadiologyExamFhirMapper $mapper): JsonResponse
    {
        Gate::authorize('viewAny', RadiologyExam::class);
        $pemeriksaan->load(MasterRadiologiService::EXAM_RELATIONS);

        return response()->json([
            'status' => $mapper->status($pemeriksaan),
            'kendala' => $mapper->missing($pemeriksaan),
            'peringatan' => $mapper->warnings($pemeriksaan),
            'proyeksi' => $pemeriksaan->proyeksi()->map(fn ($p) => ['id' => $p->id, 'kode' => $p->kode, 'nama' => $p->nama])->values(),
            'fhir' => $mapper->preview($pemeriksaan),
        ]);
    }
}
