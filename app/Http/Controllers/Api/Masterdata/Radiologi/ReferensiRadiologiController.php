<?php

namespace App\Http\Controllers\Api\Masterdata\Radiologi;

use App\Enums\Radiologi\JenisReferensi;
use App\Enums\Radiologi\RuteKontras;
use App\Http\Controllers\Controller;
use App\Http\Requests\Radiologi\ListMasterRadiologiRequest;
use App\Http\Requests\Radiologi\SaveReferensiRequest;
use App\Http\Resources\Radiologi\ReferensiRadiologiResource;
use App\Models\RadiologyExam;
use App\Models\RadiologyReference;
use App\Services\Radiologi\MasterRadiologiService;
use App\Support\Radiologi\DicomModality;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ReferensiRadiologiController extends Controller
{
    public function __construct(private readonly MasterRadiologiService $service) {}

    /** GET /master-radiologi/ringkasan */
    public function ringkasan(): JsonResponse
    {
        Gate::authorize('viewAny', RadiologyExam::class);

        return response()->json($this->service->ringkasan());
    }

    /** GET /master-radiologi/opsi -> referensi aktif + daftar kode DICOM + rute kontras */
    public function opsi(): JsonResponse
    {
        Gate::authorize('viewAny', RadiologyExam::class);

        return response()->json([
            ...$this->service->opsi(),
            'dicom' => collect(DicomModality::CODES)->map(fn ($nama, $kode) => ['kode' => $kode, 'nama' => $nama])->values(),
            'ruteKontras' => collect(RuteKontras::cases())->map(fn (RuteKontras $r) => ['value' => $r->value, 'label' => $r->label()]),
            'jenis' => collect(JenisReferensi::cases())->map(fn (JenisReferensi $j) => [
                'value' => $j->value, 'label' => $j->label(), 'sistemKode' => $j->sistemKode(),
            ]),
        ]);
    }

    /** GET /master-radiologi/referensi?jenis=&q=&status=&page=&limit= */
    public function index(ListMasterRadiologiRequest $request): JsonResponse
    {
        $p = $this->service->listReferensi(
            JenisReferensi::from($request->validated('jenis')),
            $request->term(),
            ['status' => $request->validated('status')],
            $request->pageNumber(),
            $request->perPage(),
        );

        return response()->json([
            'data' => ReferensiRadiologiResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
        ]);
    }

    /** POST /master-radiologi/referensi */
    public function store(SaveReferensiRequest $request): JsonResponse
    {
        $ref = $this->service->simpanReferensi(null, $request->jenis(), $request->toAttributes(), $request->user()?->id);

        return response()->json(['message' => 'Data berhasil ditambahkan.', 'data' => new ReferensiRadiologiResource($ref)], 201);
    }

    /** PUT /master-radiologi/referensi/{referensi} (jenis tidak bisa diubah) */
    public function update(SaveReferensiRequest $request, RadiologyReference $referensi): JsonResponse
    {
        $ref = $this->service->simpanReferensi($referensi, $referensi->jenis, $request->toAttributes(), $request->user()?->id);

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new ReferensiRadiologiResource($ref)]);
    }

    /** PATCH /master-radiologi/referensi/{referensi}/status { aktif } */
    public function status(Request $request, RadiologyReference $referensi): JsonResponse
    {
        Gate::authorize('manage', RadiologyReference::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];

        $ref = $this->service->statusReferensi($referensi, $aktif, $request->user()?->id);

        return response()->json([
            'message' => $aktif ? 'Data diaktifkan.' : 'Data dinonaktifkan.',
            'data' => new ReferensiRadiologiResource($ref),
        ]);
    }
}
