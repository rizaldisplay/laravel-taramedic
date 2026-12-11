<?php

namespace App\Http\Controllers\Api\Masterdata\Layanan;

use App\Enums\Tarif\Penjamin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Layanan\ImportLayananRequest;
use App\Http\Requests\Layanan\ListLayananRequest;
use App\Http\Requests\Layanan\SaveLayananRequest;
use App\Http\Resources\Layanan\LayananResource;
use App\Models\ClinicService;
use App\Models\ClinicServiceHistory;
use App\Models\ClinicServiceTariff;
use App\Services\Layanan\MasterLayananService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LayananController extends Controller
{
    public function __construct(private readonly MasterLayananService $service) {}

    /** GET /master-layanan?q=&status=&urut=&arah=&page=&limit= */
    public function index(ListLayananRequest $request): JsonResponse
    {
        $p = $this->service->list($request->filters(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => LayananResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
            'ringkasan' => [
                'total' => ClinicService::query()->count(),
                'aktif' => ClinicService::query()->where('is_active', true)->count(),
            ],
        ]);
    }

    /** POST /master-layanan */
    public function store(SaveLayananRequest $request): JsonResponse
    {
        $s = $this->service->simpan(null, $request->toAttributes(), $request->user()?->id);

        return response()->json(['message' => 'Layanan berhasil ditambahkan.', 'data' => new LayananResource($s)], 201);
    }

    /** PUT /master-layanan/{layanan} */
    public function update(SaveLayananRequest $request, ClinicService $layanan): JsonResponse
    {
        $s = $this->service->simpan($layanan, $request->toAttributes(), $request->user()?->id);

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new LayananResource($s)]);
    }

    /** PATCH /master-layanan/{layanan}/status { aktif } */
    public function status(Request $request, ClinicService $layanan): JsonResponse
    {
        Gate::authorize('manage', ClinicService::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $s = $this->service->ubahStatus($layanan, $aktif, $request->user()?->id);

        return response()->json([
            'message' => $aktif ? 'Layanan diaktifkan.' : 'Layanan dinonaktifkan.',
            'data' => new LayananResource($s),
        ]);
    }

    /** GET /master-layanan/{layanan}/riwayat -> riwayat perubahan + riwayat tarif */
    public function riwayat(ClinicService $layanan): JsonResponse
    {
        Gate::authorize('viewAny', ClinicService::class);

        return response()->json([
            'riwayat' => $this->service->riwayat($layanan)->map(fn (ClinicServiceHistory $h) => [
                'id' => $h->id,
                'tanggal' => $h->created_at?->toIso8601String(),
                'aktivitas' => $h->aktivitas,
                'oleh' => $h->user?->name ?? 'Sistem',
            ])->values(),
            'tarif' => $this->service->riwayatTarif($layanan)->map(fn (ClinicServiceTariff $t) => [
                'id' => $t->id,
                'penjamin' => $t->penjamin->value,
                'nominal' => (float) $t->nominal,
                'berlakuMulai' => $t->berlaku_mulai?->toDateString(),
                'berlakuSampai' => $t->berlaku_sampai?->toDateString(),
            ])->values(),
        ]);
    }

    /** POST /master-layanan/import { rows: [...] } maks 500 */
    public function import(ImportLayananRequest $request): JsonResponse
    {
        return response()->json(['message' => 'Impor selesai.', 'data' => $this->service->impor($request->validated('rows'), $request->user()?->id)]);
    }

    /** GET /master-layanan/ekspor?(filter index) -> CSV, kolom = template impor */
    public function ekspor(ListLayananRequest $request): StreamedResponse
    {
        $query = $this->service->query($request->filters())->with('tarifAktif');
        $aman = fn (?string $v) => $v !== null && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($query, $aman) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['kode', 'nama_layanan', 'deskripsi', 'tarif_umum', 'tarif_bpjs_internal', 'tarif_asuransi_internal', 'status']);
            $query->lazy(500)->each(function (ClinicService $s) use ($out, $aman) {
                $tarif = fn (Penjamin $j) => ($t = $s->tarifBerlaku($j)) ? (int) $t->nominal : '';
                fputcsv($out, [
                    $s->kode, $aman($s->nama), $aman($s->deskripsi),
                    $tarif(Penjamin::Umum), $tarif(Penjamin::Bpjs), $tarif(Penjamin::Asuransi),
                    $s->is_active ? 'aktif' : 'nonaktif',
                ]);
            });
            fclose($out);
        }, 'master-layanan.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
