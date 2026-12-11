<?php

namespace App\Http\Controllers\Api\Masterdata\Diagnosis;

use App\Enums\Diagnosis\StatusMapping;
use App\Http\Controllers\Controller;
use App\Http\Requests\Diagnosis\ImportDiagnosisRequest;
use App\Http\Requests\Diagnosis\ListDiagnosisRequest;
use App\Http\Requests\Diagnosis\SaveDiagnosisRequest;
use App\Http\Resources\Diagnosis\DiagnosisIcd10Resource;
use App\Models\Icd10Code;
use App\Services\Diagnosis\MasterDiagnosisService;
use App\Support\Fhir\Icd10FhirMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DiagnosisIcd10Controller extends Controller
{
    public function __construct(private readonly MasterDiagnosisService $service) {}

    /** GET /master-diagnosis?q=&status=&terminologi=&mapping=&urut=&arah=&page=&limit= */
    public function index(ListDiagnosisRequest $request): JsonResponse
    {
        $p = $this->service->list($request->filters(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => DiagnosisIcd10Resource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
        ]);
    }

    /** GET /master-diagnosis/{diagnosis}/satusehat -> kesiapan + template Condition/Encounter.diagnosis */
    public function satusehat(Icd10Code $diagnosis, Icd10FhirMapper $mapper): JsonResponse
    {
        Gate::authorize('viewAny', Icd10Code::class);
        $kode = $this->service->muat($diagnosis->id);

        return response()->json([
            'status' => $mapper->status($kode),
            'kendala' => $mapper->missing($kode),
            'peringatan' => $mapper->warnings($kode),
            'fhir' => $mapper->preview($kode),
        ]);
    }

    /** POST /master-diagnosis */
    public function store(SaveDiagnosisRequest $request): JsonResponse
    {
        $kode = $this->service->simpan(null, $request->validated(), $request->user()?->id);

        return response()->json(['message' => 'Diagnosis berhasil ditambahkan.', 'data' => new DiagnosisIcd10Resource($kode)], 201);
    }

    /** PUT /master-diagnosis/{diagnosis} */
    public function update(SaveDiagnosisRequest $request, Icd10Code $diagnosis): JsonResponse
    {
        $kode = $this->service->simpan($diagnosis, $request->validated(), $request->user()?->id);

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new DiagnosisIcd10Resource($kode)]);
    }

    /** PATCH /master-diagnosis/{diagnosis}/status { aktif } */
    public function status(Request $request, Icd10Code $diagnosis): JsonResponse
    {
        Gate::authorize('manage', Icd10Code::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $kode = $this->service->ubahStatus($diagnosis, $aktif, $request->user()?->id);

        return response()->json([
            'message' => $aktif ? 'Kode diagnosis diaktifkan.' : 'Kode diagnosis dinonaktifkan.',
            'data' => new DiagnosisIcd10Resource($kode),
        ]);
    }

    /** PATCH /master-diagnosis/{diagnosis}/mapping { mappingStatus } */
    public function mapping(Request $request, Icd10Code $diagnosis): JsonResponse
    {
        Gate::authorize('manage', Icd10Code::class);
        $status = StatusMapping::from($request->validate([
            'mappingStatus' => ['required', Rule::enum(StatusMapping::class)],
        ])['mappingStatus']);
        $kode = $this->service->ubahMapping($diagnosis, $status, $request->user()?->id);

        return response()->json([
            'message' => $status === StatusMapping::TervalidasiLokal ? 'Mapping ditandai tervalidasi lokal.' : 'Mapping ditandai belum dipetakan.',
            'data' => new DiagnosisIcd10Resource($kode),
        ]);
    }

    /** POST /master-diagnosis/import { rows: [{baris?, kode, terminologi?, versi?, diagnosis, definisi?, status?}] } maks 1000 */
    public function import(ImportDiagnosisRequest $request): JsonResponse
    {
        $hasil = $this->service->impor($request->validated('rows'), $request->user()?->id);

        return response()->json(['message' => 'Impor selesai.', 'data' => $hasil]);
    }

    /** GET /master-diagnosis/ekspor?(filter sama dengan index) -> CSV */
    public function ekspor(ListDiagnosisRequest $request): StreamedResponse
    {
        $query = $this->service->query($request->filters());
        $aman = fn (?string $v) => $v !== null && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($query, $aman) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['kode', 'terminologi', 'versi', 'diagnosis', 'definisi', 'status', 'mapping_status', 'sumber']);
            $query->lazy(1000)->each(function (Icd10Code $c) use ($out, $aman) {
                fputcsv($out, [
                    $c->kode, $c->terminologi, $c->versi, $aman($c->nama), $aman($c->definisi),
                    $c->is_active ? 'aktif' : 'nonaktif', $c->mapping_status->value, $aman($c->sumber),
                ]);
            });
            fclose($out);
        }, 'master-diagnosis-icd10.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
