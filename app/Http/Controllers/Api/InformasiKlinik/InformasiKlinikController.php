<?php

namespace App\Http\Controllers\Api\InformasiKlinik;

use App\Http\Controllers\Controller;
use App\Http\Requests\InformasiKlinik\SimpanInformasiLayarRequest;
use App\Http\Requests\InformasiKlinik\SimpanProfilKlinikRequest;
use App\Http\Requests\InformasiKlinik\SimpanTeksBerjalanRequest;
use App\Models\ClinicDisplayInfo;
use App\Services\InformasiKlinik\InformasiKlinikService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Manajemen Klinik > Informasi Klinik (Superadmin/Admin Sistem) + ringkasan publik untuk layar/kiosk. */
class InformasiKlinikController extends Controller
{
    public function __construct(private readonly InformasiKlinikService $service) {}

    /** GET /informasi-klinik */
    public function show(Request $request): JsonResponse
    {
        Gate::authorize('clinic-info.manage');

        return response()->json(['data' => [
            'profil' => $this->service->formatProfil($this->service->profil()),
            'teksBerjalan' => $this->service->formatTeksBerjalan($this->service->teksBerjalan()),
            'informasi' => $this->service->daftarInformasi()->map(fn (ClinicDisplayInfo $i) => $this->service->format($i))->values(),
        ]]);
    }

    /** POST /informasi-klinik/profil (multipart) */
    public function profil(SimpanProfilKlinikRequest $request): JsonResponse
    {
        $profil = $this->service->simpanProfil($request->toData(), $request->logo(), $request->hapusLogo(), $request->user());

        return response()->json(['message' => 'Perubahan informasi klinik berhasil disimpan.', 'data' => $this->service->formatProfil($profil)]);
    }

    /** PUT /informasi-klinik/teks-berjalan */
    public function teksBerjalan(SimpanTeksBerjalanRequest $request): JsonResponse
    {
        $t = $this->service->simpanTeksBerjalan($request->toData(), $request->user());

        return response()->json(['message' => 'Pengaturan teks berjalan disimpan.', 'data' => $this->service->formatTeksBerjalan($t)]);
    }

    /** POST /informasi-klinik/informasi */
    public function store(SimpanInformasiLayarRequest $request): JsonResponse
    {
        $item = $this->service->simpanInformasi(null, $request->toData(), $request->user());

        return response()->json(['message' => 'Informasi ditambahkan.', 'data' => $this->service->format($item)], 201);
    }

    /** PUT /informasi-klinik/informasi/{informasi} */
    public function update(SimpanInformasiLayarRequest $request, ClinicDisplayInfo $informasi): JsonResponse
    {
        $item = $this->service->simpanInformasi($informasi, $request->toData(), $request->user());

        return response()->json(['message' => 'Informasi diperbarui.', 'data' => $this->service->format($item)]);
    }

    /** DELETE /informasi-klinik/informasi/{informasi} */
    public function destroy(Request $request, ClinicDisplayInfo $informasi): JsonResponse
    {
        Gate::authorize('clinic-info.manage');
        $this->service->hapusInformasi($informasi, $request->user());

        return response()->json(['message' => 'Informasi dihapus.']);
    }

    /** GET /informasi-klinik/publik (tanpa login): identitas klinik + informasi aktif untuk layar/kiosk. */
    public function publik(): JsonResponse
    {
        return response()->json(['data' => $this->service->publik()]);
    }
}
