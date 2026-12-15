<?php

namespace App\Http\Controllers\Api\PerangkatPublik;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerangkatPublik\KodePairingRequest;
use App\Http\Requests\PerangkatPublik\ListPerangkatPublikRequest;
use App\Http\Requests\PerangkatPublik\SimpanPerangkatPublikRequest;
use App\Http\Requests\PerangkatPublik\StatusPerangkatPublikRequest;
use App\Models\PublicDevice;
use App\Services\PerangkatPublik\PerangkatPublikService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** Pengaturan > Manajemen Perangkat Publik (Superadmin + Admin Sistem). */
class PerangkatPublikController extends Controller
{
    public function __construct(private readonly PerangkatPublikService $service) {}

    public function index(ListPerangkatPublikRequest $request): JsonResponse
    {
        $p = $this->service->list($request->term(), $request->filter('status'), $request->filter('jenis'), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => $p->items(),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
            'ringkasan' => $this->service->ringkasan(),
        ]);
    }

    public function opsi(): JsonResponse
    {
        Gate::authorize('public-devices.manage');

        return response()->json(['data' => $this->service->opsi()]);
    }

    public function store(SimpanPerangkatPublikRequest $request): JsonResponse
    {
        [$device, $kode] = $this->service->daftar($request->atribut(), $request->user());

        return response()->json([
            'message' => 'Perangkat didaftarkan.',
            'data' => $this->service->format($device->load('pembuat:id,name')),
            'kode' => $kode,
        ], 201);
    }

    public function update(SimpanPerangkatPublikRequest $request, PublicDevice $perangkat): JsonResponse
    {
        $device = $this->service->ubah($perangkat, $request->atribut(), $request->user());

        return response()->json(['message' => 'Perangkat diperbarui.', 'data' => $this->service->format($device->load('pembuat:id,name'))]);
    }

    public function kodeBaru(PublicDevice $perangkat): JsonResponse
    {
        Gate::authorize('public-devices.manage');
        $kode = $this->service->buatKodeBaru($perangkat, auth('api')->user());

        return response()->json([
            'message' => 'Kode pairing baru dibuat. Perangkat lama terputus.',
            'data' => $this->service->format($perangkat->refresh()->load('pembuat:id,name')),
            'kode' => $kode,
        ]);
    }

    public function status(StatusPerangkatPublikRequest $request, PublicDevice $perangkat): JsonResponse
    {
        $aktif = $request->aktif();
        $device = $this->service->ubahStatus($perangkat, $aktif, $request->user());

        return response()->json(['message' => $aktif ? 'Perangkat diaktifkan kembali.' : 'Perangkat dinonaktifkan.', 'data' => $this->service->format($device->load('pembuat:id,name'))]);
    }

    public function cabut(PublicDevice $perangkat): JsonResponse
    {
        Gate::authorize('public-devices.manage');
        $device = $this->service->cabut($perangkat, auth('api')->user());

        return response()->json(['message' => 'Akses perangkat dicabut.', 'data' => $this->service->format($device->load('pembuat:id,name'))]);
    }

    public function periksa(KodePairingRequest $request): JsonResponse
    {
        Gate::authorize('public-devices.manage');

        return response()->json(['data' => $this->service->periksaPermintaan($request->kode())]);
    }

    public function hubungkan(KodePairingRequest $request, PublicDevice $perangkat): JsonResponse
    {
        Gate::authorize('public-devices.manage');
        $device = $this->service->hubungkan($perangkat, $request->kode(), $request->user());

        return response()->json(['message' => "Perangkat dihubungkan sebagai {$device->nama}. Layar akan tersambung dalam beberapa detik.", 'data' => $this->service->format($device->load('pembuat:id,name'))]);
    }
}
