<?php

namespace App\Http\Controllers\Api\PerangkatPublik;

use App\Enums\PerangkatPublik\StatusPerangkatPublik;
use App\Http\Controllers\Controller;
use App\Http\Requests\PerangkatPublik\KodePairingRequest;
use App\Models\PublicDevice;
use App\Services\PerangkatPublik\PerangkatPublikService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Endpoint PUBLIK halaman pairing di perangkat (Mesin Antrean / Layar Antrean). Alasan publik:
 * perangkat tidak punya akun staf. Dilindungi throttle; respons hanya nama/jenis/unit perangkat
 * (tanpa PHI, tanpa id internal). Kredensial perangkat = token acak: cookie HttpOnly (bila frontend & API
 * satu site) dan salinan di body untuk header X-Perangkat-Token (bila beda site).
 */
class PairingPerangkatController extends Controller
{
    public function __construct(private readonly PerangkatPublikService $service) {}

    /** POST perangkat-publik/aktivasi { kode } — kode dari admin. */
    public function aktivasi(KodePairingRequest $request): JsonResponse
    {
        [$device, $token] = $this->service->aktivasiDenganKode($request->kode(), $request);

        return response()->json(['message' => 'Perangkat terhubung.', 'data' => $this->service->profilPerangkat($device) + ['token' => $token]])
            ->withCookie($this->cookieToken($request, $token));
    }

    /**
     * POST perangkat-publik/permintaan — kode untuk QR yang dipindai admin. `rahasia` dikirim di body
     * (disimpan di memori halaman, dikirim balik lewat header X-Pairing-Secret) agar polling tidak
     * bergantung pada cookie lintas site; rahasia hanya berguna untuk permintaan ini (10 menit).
     */
    public function permintaan(Request $request): JsonResponse
    {
        $p = $this->service->mintaPermintaan($request);

        return response()->json(['data' => $p]);
    }

    /** GET perangkat-publik/permintaan/status (header X-Pairing-Secret) — polling sampai admin menekan Hubungkan. */
    public function statusPermintaan(Request $request): JsonResponse
    {
        $rahasia = $request->header('X-Pairing-Secret');
        $hasil = $this->service->cekPermintaan(is_string($rahasia) && $rahasia !== '' ? $rahasia : null, $request);

        if ($hasil['status'] !== 'terhubung') {
            return response()->json(['data' => array_intersect_key($hasil, array_flip(['status', 'kode', 'berlakuSampai']))]);
        }

        return response()->json(['data' => [
            'status' => 'terhubung',
            'perangkat' => $this->service->profilPerangkat($hasil['device']),
            'token' => $hasil['token'],
        ]])->withCookie($this->cookieToken($request, $hasil['token']));
    }

    /** GET perangkat-publik/saya — heartbeat & cek status dari halaman kiosk/layar. */
    public function saya(Request $request): JsonResponse
    {
        $device = $this->service->dariRequest($request);

        if ($device instanceof PublicDevice && $device->status === StatusPerangkatPublik::Aktif) {
            $this->service->tandaiAktif($device, $request);
        }

        return response()->json(['data' => [
            'terhubung' => $device?->status === StatusPerangkatPublik::Aktif,
            'wajib' => (bool) config('perangkat_publik.wajib'),
            'perangkat' => $device ? $this->service->profilPerangkat($device) : null,
        ]]);
    }

    private function cookieToken(Request $request, string $token): Cookie
    {
        return $this->cookie($request, (string) config('perangkat_publik.cookie_token'), $token, (int) config('perangkat_publik.token_hari') * 24 * 60);
    }

    private function cookie(Request $request, string $nama, string $nilai, int $menit): Cookie
    {
        // SameSite=Lax: frontend & API satu site (mis. app.klinik.id + api.klinik.id / localhost beda port).
        return cookie($nama, $nilai, $menit, '/', null, $request->isSecure(), true, false, 'lax');
    }
}
