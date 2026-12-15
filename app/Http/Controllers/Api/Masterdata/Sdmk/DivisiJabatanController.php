<?php

namespace App\Http\Controllers\Api\Masterdata\Sdmk;

use App\Enums\SdmkReferenceType as T;
use App\Http\Controllers\Controller;
use App\Http\Requests\DivisiJabatan\DivisiJabatanRequest;
use App\Http\Requests\DivisiJabatan\ImporDivisiJabatanRequest;
use App\Http\Requests\DivisiJabatan\ListDivisiJabatanRequest;
use App\Http\Requests\DivisiJabatan\StatusDivisiJabatanRequest;
use App\Http\Resources\DivisiJabatan\DivisiJabatanResource;
use App\Models\SdmkReference;
use App\Services\Sdmk\DivisiJabatanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Manajemen Klinik > SDMK > Divisi & Jabatan. {jenis} = divisi | jabatan. */
class DivisiJabatanController extends Controller
{
    public function __construct(private readonly DivisiJabatanService $service) {}

    /** GET /divisi-jabatan/{jenis}?search=&status=&divisiId=&page=&perPage= -> { data, meta, ringkasan, bisaKelola } */
    public function index(ListDivisiJabatanRequest $request, string $jenis): JsonResponse
    {
        Gate::authorize('viewAny', SdmkReference::class);
        $t = T::from($jenis);
        $p = $this->service->list($t, $request->filter(), $request->pageNumber(), $request->perPage());
        DivisiJabatanResource::$divisi = $t === T::Jabatan ? $this->service->divisiUntuk($p->items()) : collect();

        return response()->json([
            'data' => DivisiJabatanResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'totalData' => $p->total()],
            'ringkasan' => $this->service->ringkasan(),
            'bisaKelola' => $request->user()->can('create', SdmkReference::class),
        ]);
    }

    /** POST /divisi-jabatan/{jenis} { kode?, nama, keterangan?, divisiId (jabatan) } -> item (201) */
    public function store(DivisiJabatanRequest $request, string $jenis): JsonResponse
    {
        Gate::authorize('create', SdmkReference::class);
        $ref = $this->service->create(T::from($jenis), $request->isian(), $request->user()?->id);

        return $this->item($ref)->response()->setStatusCode(201);
    }

    /** PUT /divisi-jabatan/{jenis}/{id} { kode, nama, keterangan?, divisiId (jabatan) } -> item */
    public function update(DivisiJabatanRequest $request, string $jenis, int $id): DivisiJabatanResource
    {
        $ref = $this->service->find(T::from($jenis), $id);
        Gate::authorize('update', $ref);

        return $this->item($this->service->update($ref, $request->isian(), $request->user()?->id));
    }

    /** PUT /divisi-jabatan/{jenis}/{id}/status { status } -> item + jumlahPenempatan (jabatan: penempatan SDMK yang memakainya) */
    public function status(StatusDivisiJabatanRequest $request, string $jenis, int $id): JsonResponse
    {
        $ref = $this->service->find(T::from($jenis), $id);
        Gate::authorize('update', $ref);
        $ref = $this->service->setStatus($ref, $request->aktif(), $request->user()?->id);

        return response()->json([
            ...$this->item($ref)->resolve($request),
            'jumlahPenempatan' => $ref->type === T::Jabatan->value ? $this->service->jumlahPenempatan($ref) : 0,
        ]);
    }

    /** GET /divisi-jabatan/{jenis}/ekspor?search=&status= -> CSV (kolom = template impor). Tanpa PHI. */
    public function ekspor(ListDivisiJabatanRequest $request, string $jenis): StreamedResponse
    {
        Gate::authorize('viewAny', SdmkReference::class);

        return $this->service->ekspor(T::from($jenis), $request->filter());
    }

    /** POST /divisi-jabatan/{jenis}/impor { rows } -> { message, data: { dibuat, diperbarui, tidakBerubah, gagal[] } } */
    public function impor(ImporDivisiJabatanRequest $request, string $jenis): JsonResponse
    {
        Gate::authorize('create', SdmkReference::class);
        $h = $this->service->impor(T::from($jenis), $request->baris(), $request->user()?->id);

        return response()->json([
            'message' => "Impor selesai: {$h['dibuat']} dibuat, {$h['diperbarui']} diperbarui, ".count($h['gagal']).' gagal.',
            'data' => $h,
        ]);
    }

    private function item(SdmkReference $ref): DivisiJabatanResource
    {
        DivisiJabatanResource::$divisi = $ref->type === T::Jabatan->value ? $this->service->divisiUntuk([$ref]) : collect();

        return new DivisiJabatanResource($ref);
    }
}
