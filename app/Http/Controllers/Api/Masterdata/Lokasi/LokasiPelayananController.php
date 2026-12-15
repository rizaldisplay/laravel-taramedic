<?php

namespace App\Http\Controllers\Api\Masterdata\Lokasi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lokasi\ChangeStatusRequest;
use App\Http\Requests\Lokasi\ImporLokasiRequest;
use App\Http\Requests\Lokasi\ListLokasiRequest;
use App\Http\Requests\Lokasi\LokasiRequest;
use App\Http\Resources\Lokasi\LokasiPelayananResource;
use App\Models\ServiceLocation;
use App\Services\Lokasi\LokasiPelayananKelolaService;
use App\Services\Lokasi\LokasiPelayananService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LokasiPelayananController extends Controller
{
    public function __construct(
        private readonly LokasiPelayananService $service,
        private readonly LokasiPelayananKelolaService $kelola,
    ) {}

    /** GET /lokasi-pelayanan?search=&status=&tipe=&page=&perPage= -> { data, meta, ringkasan } */
    public function index(ListLokasiRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', ServiceLocation::class);

        $p = $this->service->list(
            $request->validated('search'),
            $request->validated('status'),
            $request->validated('tipe'),
            $request->pageNumber(),
            $request->perPage(),
        );

        return response()->json([
            'data' => LokasiPelayananResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'total' => $p->total()],
            'ringkasan' => $this->service->summary(),
        ]);
    }

    /** GET /lokasi-pelayanan/options -> { fasyankes, induk, tipe } */
    public function options(): JsonResponse
    {
        Gate::authorize('viewAny', ServiceLocation::class);

        return response()->json($this->service->options());
    }

    /** POST /lokasi-pelayanan -> LokasiItem (201) */
    public function store(LokasiRequest $request): JsonResponse
    {
        Gate::authorize('create', ServiceLocation::class);

        $lokasi = $this->service->register($request->toData(), $request->user()?->id);

        return (new LokasiPelayananResource($lokasi))->response()->setStatusCode(201);
    }

    /** PUT /lokasi-pelayanan/{lokasi} -> LokasiItem */
    public function update(LokasiRequest $request, ServiceLocation $lokasi): LokasiPelayananResource
    {
        Gate::authorize('update', $lokasi);

        return new LokasiPelayananResource($this->service->update($lokasi, $request->toData(), $request->user()?->id));
    }

    /** PUT /lokasi-pelayanan/{lokasi}/status  { status } -> LokasiItem */
    public function status(ChangeStatusRequest $request, ServiceLocation $lokasi): LokasiPelayananResource
    {
        Gate::authorize('update', $lokasi);

        return new LokasiPelayananResource($this->service->setStatus($lokasi, $request->status(), $request->user()?->id));
    }

    /** GET /lokasi-pelayanan/pohon -> { data: LokasiItem[] (semua), ringkasan } untuk denah */
    public function pohon(): JsonResponse
    {
        Gate::authorize('viewAny', ServiceLocation::class);

        return response()->json([
            'data' => LokasiPelayananResource::collection($this->kelola->pohon()),
            'ringkasan' => $this->service->summary(),
        ]);
    }

    /** GET /lokasi-pelayanan/{lokasi}/keterkaitan -> turunan, penempatan SDMK aktif, jumlah kunjungan & jadwal */
    public function keterkaitan(ServiceLocation $lokasi): JsonResponse
    {
        Gate::authorize('view', $lokasi);

        return response()->json(['data' => $this->kelola->keterkaitan($lokasi)]);
    }

    /** GET /lokasi-pelayanan/ekspor?search=&status=&tipe= -> CSV (kolom = template impor) */
    public function ekspor(ListLokasiRequest $request): StreamedResponse
    {
        return $this->kelola->ekspor($request->safe()->only(['search', 'status', 'tipe']));
    }

    /** POST /lokasi-pelayanan/import { rows } -> { dibuat, diubah, gagal[] } */
    public function import(ImporLokasiRequest $request): JsonResponse
    {
        $hasil = $this->kelola->impor($request->baris(), $request->user()?->id);

        return response()->json([
            'message' => "Impor selesai: {$hasil['dibuat']} dibuat, {$hasil['diubah']} diperbarui, ".count($hasil['gagal']).' gagal.',
            'data' => $hasil,
        ]);
    }
}
