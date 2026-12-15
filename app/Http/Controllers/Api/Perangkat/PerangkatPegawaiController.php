<?php

namespace App\Http\Controllers\Api\Perangkat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Perangkat\ListPerangkatPegawaiRequest;
use App\Http\Requests\Perangkat\StatusPerangkatRequest;
use App\Models\TrustedDevice;
use App\Services\Perangkat\PerangkatPegawaiService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Throwable;

/** Pengaturan > Manajemen Perangkat Pegawai (Superadmin + Admin Sistem). */
class PerangkatPegawaiController extends Controller
{
    public function __construct(private readonly PerangkatPegawaiService $service) {}

    public function ringkasan(): JsonResponse
    {
        Gate::authorize('devices.manage');

        return response()->json(['data' => $this->service->ringkasan()]);
    }

    public function perangkat(ListPerangkatPegawaiRequest $request): JsonResponse
    {
        return $this->halaman($this->service->perangkat(
            $request->term(), $request->filter('status'), $request->pageNumber(), $request->perPage(), $this->didSaya(), (int) $request->user()->id,
        ));
    }

    public function sesi(ListPerangkatPegawaiRequest $request): JsonResponse
    {
        return $this->halaman($this->service->sesi(
            $request->term(), $request->pageNumber(), $request->perPage(), $this->didSaya(), (int) $request->user()->id,
        ));
    }

    public function riwayatLogin(ListPerangkatPegawaiRequest $request): JsonResponse
    {
        return $this->halaman($this->service->riwayatLogin(
            $request->term(), $request->filter('hasil'), $request->filter('dari'), $request->filter('sampai'), $request->pageNumber(), $request->perPage(),
        ));
    }

    public function audit(ListPerangkatPegawaiRequest $request): JsonResponse
    {
        return $this->halaman($this->service->audit($request->term(), $request->pageNumber(), $request->perPage()));
    }

    /** DELETE /perangkat-pegawai/sesi/{sesi}: akhiri semua sesi akun di perangkat itu. */
    public function akhiriSesi(int $sesi): JsonResponse
    {
        Gate::authorize('devices.manage');
        $this->service->akhiriSesi($sesi, auth('api')->user(), $this->didSaya());

        return response()->json(['message' => 'Sesi diakhiri.']);
    }

    /** PATCH /perangkat-pegawai/perangkat/{perangkat}/status { diblokir } */
    public function status(StatusPerangkatRequest $request, TrustedDevice $perangkat): JsonResponse
    {
        $blokir = $request->diblokir();
        $this->service->ubahStatus($perangkat, $blokir, $request->user(), $this->didSaya());

        return response()->json(['message' => $blokir ? 'Perangkat diblokir.' : 'Blokir perangkat dibuka.']);
    }

    private function halaman(LengthAwarePaginator $p): JsonResponse
    {
        return response()->json([
            'data' => $p->items(),
            'meta' => ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())],
        ]);
    }

    /** Perangkat admin yang sedang dipakai (klaim `did` access token), untuk mencegah memblokir diri sendiri. */
    private function didSaya(): ?string
    {
        try {
            $did = auth('api')->payload()->get('did');
        } catch (Throwable) {
            return null;
        }

        return is_string($did) ? $did : null;
    }
}
