<?php

namespace App\Http\Controllers\Api\Masterdata\Tindakan;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tindakan\ImportTindakanRequest;
use App\Http\Requests\Tindakan\ListTindakanRequest;
use App\Http\Requests\Tindakan\SaveTindakanRequest;
use App\Http\Resources\Tindakan\TindakanResource;
use App\Models\Procedure;
use App\Models\ProcedureHistory;
use App\Models\ProcedureTariff;
use App\Services\Tindakan\MasterTindakanService;
use App\Support\Fhir\ProcedureFhirMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TindakanController extends Controller
{
    public function __construct(private readonly MasterTindakanService $service) {}

    /** GET /master-tindakan?q=&kategori=&status=&mapping=&scope=&urut=&arah=&page=&limit= */
    public function index(ListTindakanRequest $request): JsonResponse
    {
        $p = $this->service->list($request->filters(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => TindakanResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
        ]);
    }

    /** GET /master-tindakan/opsi -> kategori (+SNOMED), unit/poli aktif, profesi SDMK, kode berikutnya */
    public function opsi(): JsonResponse
    {
        Gate::authorize('viewAny', Procedure::class);

        return response()->json($this->service->opsi());
    }

    /** POST /master-tindakan */
    public function store(SaveTindakanRequest $request): JsonResponse
    {
        $p = $this->service->simpan(null, $request->toAttributes(), $request->user()?->id);

        return response()->json(['message' => 'Tindakan berhasil ditambahkan.', 'data' => new TindakanResource($p)], 201);
    }

    /** PUT /master-tindakan/{tindakan} */
    public function update(SaveTindakanRequest $request, Procedure $tindakan): JsonResponse
    {
        $p = $this->service->simpan($tindakan, $request->toAttributes(), $request->user()?->id);

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new TindakanResource($p)]);
    }

    /** PATCH /master-tindakan/{tindakan}/status { aktif } */
    public function status(Request $request, Procedure $tindakan): JsonResponse
    {
        Gate::authorize('manage', Procedure::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $p = $this->service->ubahStatus($tindakan, $aktif, $request->user()?->id);

        return response()->json([
            'message' => $aktif ? 'Tindakan diaktifkan.' : 'Tindakan dinonaktifkan.',
            'data' => new TindakanResource($p),
        ]);
    }

    /** GET /master-tindakan/{tindakan}/riwayat -> riwayat perubahan + riwayat tarif */
    public function riwayat(Procedure $tindakan): JsonResponse
    {
        Gate::authorize('viewAny', Procedure::class);

        return response()->json([
            'riwayat' => $this->service->riwayat($tindakan)->map(fn (ProcedureHistory $h) => [
                'id' => $h->id,
                'tanggal' => $h->created_at?->toIso8601String(),
                'aktivitas' => $h->aktivitas,
                'oleh' => $h->user?->name ?? 'Sistem',
            ])->values(),
            'tarif' => $this->service->riwayatTarif($tindakan)->map(fn (ProcedureTariff $t) => [
                'id' => $t->id,
                'penjamin' => $t->penjamin->value,
                'nominal' => (float) $t->nominal,
                'berlakuMulai' => $t->berlaku_mulai?->toDateString(),
                'berlakuSampai' => $t->berlaku_sampai?->toDateString(),
            ])->values(),
        ]);
    }

    /** GET /master-tindakan/{tindakan}/satusehat -> kesiapan + template Procedure */
    public function satusehat(Procedure $tindakan, ProcedureFhirMapper $mapper): JsonResponse
    {
        Gate::authorize('viewAny', Procedure::class);
        $p = $this->service->muat($tindakan->id);

        return response()->json([
            'status' => $mapper->status($p),
            'kendala' => $mapper->missing($p),
            'peringatan' => $mapper->warnings($p),
            'fhir' => $mapper->preview($p),
        ]);
    }

    /** POST /master-tindakan/import { rows: [...] } maks 500 */
    public function import(ImportTindakanRequest $request): JsonResponse
    {
        return response()->json(['message' => 'Impor selesai.', 'data' => $this->service->impor($request->validated('rows'), $request->user()?->id)]);
    }

    /** GET /master-tindakan/ekspor?(filter index) -> CSV, kolom = template impor */
    public function ekspor(ListTindakanRequest $request): StreamedResponse
    {
        $query = $this->service->query($request->filters())->with(['poli', 'tarifAktif']);
        $profesi = $this->service->profesiLabel();
        $aman = fn (?string $v) => $v !== null && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($query, $aman, $profesi) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['kode', 'nama_tindakan', 'kategori', 'unit_scope', 'profesi', 'icd9_cm', 'icd9_display', 'kptl', 'snomed_ct', 'tarif_umum', 'tarif_bpjs', 'status', 'ringkasan']);
            $query->lazy(500)->each(function (Procedure $p) use ($out, $aman, $profesi) {
                $tarif = fn (string $j) => $p->tarifAktif->first(fn (ProcedureTariff $t) => $t->penjamin->value === $j)?->nominal;
                fputcsv($out, [
                    $p->kode, $aman($p->nama), $p->kategori->label(), $p->poli ? ($p->poli->kode ?: $p->poli->name) : 'Semua unit',
                    collect($p->profesi ?? [])->map(fn ($v) => $profesi[$v] ?? $v)->implode(';'),
                    $p->icd9cm_code, $aman($p->icd9cm_display), $aman($p->kptl_code), $p->snomed_code,
                    $tarif('umum') !== null ? (int) $tarif('umum') : '', $tarif('bpjs') !== null ? (int) $tarif('bpjs') : '',
                    $p->is_active ? 'aktif' : 'nonaktif', $aman($p->ringkasan),
                ]);
            });
            fclose($out);
        }, 'master-tindakan.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
