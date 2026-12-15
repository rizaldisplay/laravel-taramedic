<?php

namespace App\Http\Controllers\Api\Pengguna;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pengguna\AturAksesPenggunaRequest;
use App\Http\Requests\Pengguna\ListPenggunaRequest;
use App\Http\Requests\Pengguna\StatusPenggunaRequest;
use App\Http\Resources\Pengguna\PenggunaResource;
use App\Models\User;
use App\Services\Pengguna\PenggunaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** Pengguna & Hak Akses (khusus admin). */
class PenggunaController extends Controller
{
    public function __construct(private readonly PenggunaService $service) {}

    /** GET /pengguna?q=&status=aktif|nonaktif|semua&page=&limit= */
    public function index(ListPenggunaRequest $request): JsonResponse
    {
        $p = $this->service->list($request->term(), $request->statusFilter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => PenggunaResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
        ]);
    }

    /** GET /pengguna/opsi: peran sistem + unit kerja aktif. */
    public function opsi(): JsonResponse
    {
        Gate::authorize('viewAny', User::class);

        return response()->json(['data' => $this->service->opsi()]);
    }

    /** PUT /pengguna/{pengguna}/akses */
    public function akses(AturAksesPenggunaRequest $request, User $pengguna): JsonResponse
    {
        $user = $this->service->aturAkses($pengguna, $request->toAttributes(), $request->user());

        return response()->json(['message' => 'Peran & penempatan tersimpan.', 'data' => new PenggunaResource($user)]);
    }

    /** PATCH /pengguna/{pengguna}/status { aktif } */
    public function status(StatusPenggunaRequest $request, User $pengguna): JsonResponse
    {
        $aktif = $request->aktif();
        $user = $this->service->ubahStatus($pengguna, $aktif, $request->user());

        return response()->json(['message' => $aktif ? 'Akun diaktifkan.' : 'Akun dinonaktifkan.', 'data' => new PenggunaResource($user)]);
    }
}
