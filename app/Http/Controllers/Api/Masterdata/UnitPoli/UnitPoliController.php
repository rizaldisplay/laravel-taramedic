<?php

namespace App\Http\Controllers\Api\Masterdata\UnitPoli;

use App\DTOs\Masterdata\UnitPoliData as MasterdataUnitPoliData;
use App\Enums\Masterdata\UnitPoli\StatusUnit;
use App\Http\Controllers\Controller;
use App\Http\Requests\UnitPoli\ChangeStatusRequest;
use App\Http\Requests\UnitPoli\ImporUnitPoliRequest;
use App\Http\Requests\UnitPoli\ListUnitPoliRequest;
use App\Http\Requests\UnitPoli\PengaturanUnitRequest;
use App\Http\Requests\UnitPoli\TugaskanPetugasRequest;
use App\Http\Requests\UnitPoli\UnitPoliRequest;
use App\Http\Resources\UnitPoli\UnitPoliResource;
use App\Models\Poli;
use App\Models\User;
use App\Services\UnitPoli\UnitPoliKelolaService;
use App\Services\UnitPoliService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UnitPoliController extends Controller
{
    public function __construct(
        private readonly UnitPoliService $service,
        private readonly UnitPoliKelolaService $kelola,
    ) {}

    /** GET /unit-poli?search=&status=&jenis=&page=&perPage= -> { data, meta, ringkasan } */
    public function index(ListUnitPoliRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Poli::class);

        $p = $this->service->list(
            $request->validated('search'),
            $request->validated('status'),
            $request->validated('jenis'),
            $request->pageNumber(),
            $request->perPage(),
        );

        return response()->json([
            'data' => UnitPoliResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'total' => $p->total()],
            'ringkasan' => $this->service->summary(),
        ]);
    }

    /** GET /unit-poli/options -> { fasyankes: Opsi[], jenis: Opsi[] } */
    public function options(): JsonResponse
    {
        Gate::authorize('viewAny', Poli::class);

        return response()->json($this->service->options());
    }

    /** POST /unit-poli -> UnitPoliItem (201) */
    public function store(UnitPoliRequest $request): JsonResponse
    {
        Gate::authorize('create', Poli::class);

        $data = $request->toData();
        $poli = $this->service->register(new MasterdataUnitPoliData(...get_object_vars($data)), $request->user()?->id);

        return (new UnitPoliResource($poli))->response()->setStatusCode(201);
    }

    /** PUT /unit-poli/{poli} -> UnitPoliItem */
    public function update(UnitPoliRequest $request, Poli $poli): UnitPoliResource
    {
        Gate::authorize('update', $poli);

        $data = $request->toData();

        return new UnitPoliResource($this->service->update($poli, new MasterdataUnitPoliData(...get_object_vars($data)), $request->user()?->id));
    }

    /** PUT /unit-poli/{poli}/status  { status } -> UnitPoliItem */
    public function status(ChangeStatusRequest $request, Poli $poli): UnitPoliResource
    {
        Gate::authorize('update', $poli);

        return new UnitPoliResource($this->service->setStatus($poli, StatusUnit::from($request->status()->value), $request->user()?->id));
    }

    /** GET /unit-poli/{poli}/keterkaitan -> dokter, penempatan, loket, lokasi, jumlah akun staf */
    public function keterkaitan(Poli $poli): JsonResponse
    {
        Gate::authorize('view', $poli);

        return response()->json(['data' => $this->kelola->keterkaitan($poli)]);
    }

    /** GET /unit-poli/ekspor?search=&status=&jenis= -> CSV (kolom = template impor) */
    public function ekspor(ListUnitPoliRequest $request): StreamedResponse
    {
        Gate::authorize('viewAny', Poli::class);

        return $this->kelola->ekspor($request->safe()->only(['search', 'status', 'jenis']));
    }

    /** POST /unit-poli/import { rows } -> { dibuat, diubah, gagal[] } */
    public function import(ImporUnitPoliRequest $request): JsonResponse
    {
        $hasil = $this->kelola->impor($request->baris(), $request->user()?->id);

        return response()->json([
            'message' => "Impor selesai: {$hasil['dibuat']} dibuat, {$hasil['diubah']} diperbarui, ".count($hasil['gagal']).' gagal.',
            'data' => $hasil,
        ]);
    }

    /** GET /unit-poli/{poli}/pengaturan -> mode layanan, kuota, petugas, tenaga kesehatan */
    public function pengaturan(Poli $poli): JsonResponse
    {
        Gate::authorize('view', $poli);

        return response()->json(['data' => $this->kelola->pengaturan($poli), 'opsiMode' => UnitPoliKelolaService::opsiMode()]);
    }

    /** PUT /unit-poli/{poli}/pengaturan */
    public function simpanPengaturan(PengaturanUnitRequest $request, Poli $poli): JsonResponse
    {
        return response()->json([
            'message' => "Pengaturan {$poli->name} disimpan.",
            'data' => $this->kelola->simpanPengaturan($poli, $request->toData(), $request->user()),
        ]);
    }

    /** GET /unit-poli/petugas-tersedia?q= -> akun staf aktif (maks. 20) */
    public function petugasTersedia(Request $request): JsonResponse
    {
        Gate::authorize('create', Poli::class);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '';

        return response()->json(['data' => $this->kelola->cariPetugas(trim($q))]);
    }

    /** POST /unit-poli/{poli}/petugas { userId } */
    public function tugaskan(TugaskanPetugasRequest $request, Poli $poli): JsonResponse
    {
        $target = User::query()->findOrFail($request->validated('userId'));
        $petugas = $this->kelola->tugaskan($poli, $target, $request->user());

        return response()->json(['message' => "{$target->name} ditugaskan ke {$poli->name}.", 'data' => $petugas]);
    }

    /** DELETE /unit-poli/{poli}/petugas/{user} */
    public function lepas(Request $request, Poli $poli, User $user): JsonResponse
    {
        Gate::authorize('update', $poli);
        $this->kelola->lepas($poli, $user, $request->user());

        return response()->json(['message' => "{$user->name} dilepas dari {$poli->name}."]);
    }
}
