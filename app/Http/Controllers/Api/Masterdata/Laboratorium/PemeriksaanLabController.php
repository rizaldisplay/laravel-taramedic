<?php

namespace App\Http\Controllers\Api\Masterdata\Laboratorium;

use App\Enums\Laboratorium\StatusPemetaanLoinc;
use App\Http\Controllers\Controller;
use App\Http\Requests\Laboratorium\ImportPemeriksaanLabRequest;
use App\Http\Requests\Laboratorium\ListPemeriksaanLabRequest;
use App\Http\Requests\Laboratorium\SavePemeriksaanLabRequest;
use App\Http\Requests\Laboratorium\SaveRujukanLabRequest;
use App\Http\Resources\Laboratorium\PemeriksaanLabResource;
use App\Models\LabTest;
use App\Services\Laboratorium\MasterLaboratoriumService;
use App\Support\Fhir\LabTestFhirMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PemeriksaanLabController extends Controller
{
    public function __construct(private readonly MasterLaboratoriumService $service) {}

    /** GET /master-laboratorium/pemeriksaan?q=&status=&kategori=&loinc=&tampil=&page=&limit= */
    public function index(ListPemeriksaanLabRequest $request): JsonResponse
    {
        $p = $this->service->list($request->filters(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => PemeriksaanLabResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
        ]);
    }

    public function store(SavePemeriksaanLabRequest $request): JsonResponse
    {
        $t = $this->service->simpan(null, $request->toAttributes(), $request->user()?->id);

        return response()->json(['message' => 'Item pemeriksaan ditambahkan.', 'data' => new PemeriksaanLabResource($t)], 201);
    }

    public function update(SavePemeriksaanLabRequest $request, LabTest $pemeriksaan): JsonResponse
    {
        $t = $this->service->simpan($pemeriksaan, $request->toAttributes(), $request->user()?->id);

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new PemeriksaanLabResource($t)]);
    }

    /** PATCH {id}/status { aktif } */
    public function status(Request $request, LabTest $pemeriksaan): JsonResponse
    {
        Gate::authorize('manage', LabTest::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $t = $this->service->ubahStatus($pemeriksaan, $aktif, $request->user()?->id);

        return response()->json(['message' => $aktif ? 'Item diaktifkan.' : 'Item dinonaktifkan.', 'data' => new PemeriksaanLabResource($t)]);
    }

    /** PATCH {id}/loinc { status: perlu_ditinjau|terpetakan_lokal } */
    public function loinc(Request $request, LabTest $pemeriksaan): JsonResponse
    {
        Gate::authorize('manage', LabTest::class);
        $s = StatusPemetaanLoinc::from($request->validate(['status' => ['required', Rule::enum(StatusPemetaanLoinc::class)]])['status']);
        $t = $this->service->ubahStatusLoinc($pemeriksaan, $s, $request->user()?->id);

        return response()->json([
            'message' => $s === StatusPemetaanLoinc::TerpetakanLokal ? 'Pemetaan LOINC divalidasi lokal.' : 'Pemetaan LOINC ditandai perlu ditinjau.',
            'data' => new PemeriksaanLabResource($t),
        ]);
    }

    /** PUT {id}/rujukan { rujukan: [...] } — mengganti seluruh rentang rujukan. */
    public function rujukan(SaveRujukanLabRequest $request, LabTest $pemeriksaan): JsonResponse
    {
        $t = $this->service->simpanRujukan($pemeriksaan, $request->validated('rujukan'), $request->user()?->id);

        return response()->json(['message' => 'Rentang rujukan tersimpan.', 'data' => new PemeriksaanLabResource($t)]);
    }

    /** GET {id}/satusehat -> kesiapan + template ServiceRequest/Specimen/Observation */
    public function satusehat(LabTest $pemeriksaan, LabTestFhirMapper $mapper): JsonResponse
    {
        Gate::authorize('viewAny', LabTest::class);
        $t = $this->service->muat($pemeriksaan->id);

        return response()->json([
            'status' => $mapper->status($t),
            'kendala' => $mapper->missing($t),
            'peringatan' => $mapper->warnings($t),
            'fhir' => $mapper->preview($t),
        ]);
    }

    public function import(ImportPemeriksaanLabRequest $request): JsonResponse
    {
        return response()->json(['message' => 'Impor selesai.', 'data' => $this->service->impor($request->validated('rows'), $request->user()?->id)]);
    }

    /** GET ekspor?(filter index) -> CSV, kolom = template impor */
    public function ekspor(ListPemeriksaanLabRequest $request): StreamedResponse
    {
        $query = $this->service->query($request->filters())->with(['kategori', 'spesimen']);
        $aman = fn (?string $v) => $v !== null && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($query, $aman) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['kode_internal', 'nama_pemeriksaan', 'kategori', 'spesimen', 'jenis_hasil', 'metode', 'waktu_menit', 'permintaan_dokter', 'status', 'loinc', 'loinc_display', 'satuan']);
            $query->lazy(500)->each(function (LabTest $t) use ($out, $aman) {
                fputcsv($out, [
                    $t->kode, $aman($t->nama), $aman($t->kategori?->nama), $aman($t->spesimen?->nama), $t->jenis_hasil->label(),
                    $aman($t->metode), $t->waktu_menit, $t->tampil_permintaan ? 'Tampil' : 'Sembunyi', $t->is_active ? 'aktif' : 'nonaktif',
                    $t->loinc_code, $aman($t->loinc_display), $aman($t->satuan),
                ]);
            });
            fclose($out);
        }, 'katalog-pemeriksaan-laboratorium.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
