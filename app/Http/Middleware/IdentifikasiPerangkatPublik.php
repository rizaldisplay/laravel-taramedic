<?php

namespace App\Http\Middleware;

use App\Enums\PerangkatPublik\StatusPerangkatPublik;
use App\Services\PerangkatPublik\PerangkatPublikService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoint publik antrean (kiosk / layar TV): kenali perangkat dari cookie HttpOnly dan catat
 * aktivitasnya (cookie HttpOnly atau header X-Perangkat-Token). Bila PUBLIC_DEVICE_ENFORCE=true, hanya perangkat aktif dengan jenis yang sesuai
 * yang boleh lewat. Pemakaian: `perangkat.publik:kiosk` atau `perangkat.publik:display`.
 */
class IdentifikasiPerangkatPublik
{
    public function __construct(private readonly PerangkatPublikService $service) {}

    public function handle(Request $request, Closure $next, string ...$jenis): Response
    {
        $device = $this->service->dariRequest($request);
        $sah = $device !== null
            && $device->status === StatusPerangkatPublik::Aktif
            && ($jenis === [] || in_array($device->jenis->value, $jenis, true));

        if ($sah) {
            $this->service->tandaiAktif($device, $request);
            $request->attributes->set('perangkatPublik', $device);

            return $next($request);
        }

        if (! config('perangkat_publik.wajib')) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'message' => 'Perangkat ini belum terhubung atau aksesnya dinonaktifkan. Hubungkan lewat halaman Pairing Perangkat.',
            'error_code' => 'perangkat_belum_terhubung',
        ], 401);
    }
}
