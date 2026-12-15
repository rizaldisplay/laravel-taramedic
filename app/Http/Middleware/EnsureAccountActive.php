<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hak akses diperiksa ulang di setiap request: token JWT milik akun yang sudah
 * dinonaktifkan langsung ditolak (401), tidak menunggu token kedaluwarsa.
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() !== null) {
            $user = auth('api')->user();

            if ($user !== null && ! $user->isActive()) {
                auth('api')->logout();

                return response()->json([
                    'success' => false,
                    'message' => 'Akun Anda telah dinonaktifkan. Hubungi administrator.',
                    'error_code' => 'akun_nonaktif',
                ], 401);
            }
        }

        return $next($request);
    }
}
