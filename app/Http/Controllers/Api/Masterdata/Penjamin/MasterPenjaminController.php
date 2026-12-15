<?php

namespace App\Http\Controllers\Api\Masterdata\Penjamin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Penjamin\SimpanPenjaminRequest;
use App\Models\Payer;
use App\Services\Penjamin\MasterPenjaminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Organisasi > Unit & Poli > Master penjamin. Baca: akun aktif; ubah: Superadmin/Admin Sistem. */
class MasterPenjaminController extends Controller
{
    public function __construct(private readonly MasterPenjaminService $service) {}

    /** GET /master-penjamin?q=&status=aktif|nonaktif&jenisTarif=&page=&perPage= */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('payers.view');
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['aktif', 'nonaktif'])],
            'jenisTarif' => ['nullable', Rule::in(array_column(MasterPenjaminService::opsiJenisTarif(), 'value'))],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $p = $this->service->list(trim($v['q'] ?? ''), $v['status'] ?? null, $v['jenisTarif'] ?? null, (int) ($v['page'] ?? 1), (int) ($v['perPage'] ?? 10));

        return response()->json([
            'data' => collect($p->items())->map(fn (Payer $x) => $this->service->format($x))->values(),
            'meta' => ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'totalData' => $p->total()],
            'ringkasan' => $this->service->ringkasan(),
            'opsiJenisTarif' => MasterPenjaminService::opsiJenisTarif(),
        ]);
    }

    /** POST /master-penjamin */
    public function store(SimpanPenjaminRequest $request): JsonResponse
    {
        $p = $this->service->simpan(null, $request->toData(), $request->user());

        return response()->json(['message' => "{$p->nama} ditambahkan.", 'data' => $this->service->format($p)], 201);
    }

    /** PUT /master-penjamin/{payer} */
    public function update(SimpanPenjaminRequest $request, Payer $payer): JsonResponse
    {
        $p = $this->service->simpan($payer, $request->toData(), $request->user());

        return response()->json(['message' => "Perubahan {$p->nama} disimpan.", 'data' => $this->service->format($p)]);
    }

    /** PATCH /master-penjamin/{payer}/status { aktif } */
    public function status(Request $request, Payer $payer): JsonResponse
    {
        Gate::authorize('payers.manage');
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $p = $this->service->ubahStatus($payer, $aktif, $request->user());

        return response()->json(['message' => $aktif ? "{$p->nama} diaktifkan." : "{$p->nama} dinonaktifkan.", 'data' => $this->service->format($p)]);
    }

    /** DELETE /master-penjamin/{payer} */
    public function destroy(Request $request, Payer $payer): JsonResponse
    {
        Gate::authorize('payers.manage');
        $this->service->hapus($payer, $request->user());

        return response()->json(['message' => "{$payer->nama} dihapus."]);
    }
}
