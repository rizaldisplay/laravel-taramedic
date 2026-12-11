<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRole
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     * @param  string  ...$roles
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        // 1. Cek apakah user sudah terautentikasi via JWT Guard
        $user = auth('api')->user();

        if (! $user) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated. Silakan login terlebih dahulu.',
            ], 401);
        }

        // 2. Cek apakah role user saat ini ada dalam daftar role yang diizinkan
        if (! $user->hasRole(...$roles)) {
            return response()->json([
                'status' => false,
                'message' => 'Forbidden. Anda tidak memiliki akses ke resource ini.',
                'required_roles' => $roles,
                'your_role' => $user->role?->value,
            ], 403);
        }

        return $next($request);
    }
}
