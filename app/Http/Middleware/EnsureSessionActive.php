<?php

namespace App\Http\Middleware;

use App\Models\RefreshToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Sesi per perangkat: access token yang membawa klaim `did` hanya berlaku selama perangkat
 * itu masih punya refresh token aktif. Saat admin mengakhiri sesi / memblokir perangkat
 * (atau pengguna logout), access token lama langsung ditolak, tidak menunggu kedaluwarsa.
 * Token tanpa klaim `did` (terbit sebelum fitur ini) dilewati.
 */
class EnsureSessionActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() === null) {
            return $next($request);
        }

        try {
            $user = auth('api')->user();
            $deviceId = $user ? auth('api')->payload()->get('did') : null;
        } catch (Throwable) {
            return $next($request); // token tidak valid: biar middleware auth yang menjawab
        }

        if (! is_string($deviceId) || $deviceId === '') {
            return $next($request);
        }

        $aktif = RefreshToken::query()
            ->where('user_id', $user->id)
            ->where('device_id', $deviceId)
            ->where('is_revoked', false)
            ->where('expires_at', '>', now())
            ->exists();

        if (! $aktif) {
            auth('api')->logout();

            return response()->json([
                'success' => false,
                'message' => 'Sesi Anda telah berakhir. Silakan login kembali.',
                'error_code' => 'sesi_berakhir',
            ], 401);
        }

        return $next($request);
    }
}
