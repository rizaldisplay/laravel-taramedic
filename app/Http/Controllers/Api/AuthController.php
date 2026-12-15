<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendWhatsAppOtp;
use App\Models\OtpCode;
use App\Models\RefreshToken;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Perangkat\IdentitasPerangkat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class AuthController extends Controller
{
    private const OTP_TTL_MINUTES = 5;

    private const OTP_MAX_ATTEMPTS = 5;

    /**
     * Step 1: Login Username + Password
     * Jika 2FA aktif -> Kirim OTP WA. Jika tidak -> Langsung terbitkan Token.
     */
    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $user = User::where('username', $request->username)->first();

        // 1. Validasi Kredensial Pengguna
        if (! $user || ! Hash::check($request->password, $user->password)) {
            // Hanya akun yang ada yang dicatat; username yang diketik tidak disimpan.
            if ($user) {
                AuditLogService::record($user->id, 'auth.login_failed', 'Login gagal: password salah', $request, $this->jejakPerangkat($request));
            }

            return response()->json([
                'status' => false,
                'message' => 'Username atau password salah',
            ], 401);
        }

        if (! $user->isActive()) {
            return $this->akunNonaktif();
        }

        if ($this->perangkatDiblokir($user, $request)) {
            return $this->tolakPerangkatDiblokir($user, $request);
        }

        // 2. Cek Status 2FA Pengguna
        if ($user->two_factor_enabled) {
            // --- ALUR DENGAN 2FA (KIRIM OTP) ---

            if (blank($user->phone_number)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Nomor WhatsApp akun ini belum diatur. Hubungi administrator.',
                ], 422);
            }

            $otpRandom = (string) random_int(100000, 999999);

            // Nonaktifkan OTP lama
            OtpCode::where('user_id', $user->id)
                ->where('is_used', false)
                ->update(['is_used' => true]);

            // Simpan OTP baru sebagai hash
            $otpCode = OtpCode::create([
                'user_id' => $user->id,
                'otp' => Hash::make($otpRandom),
                'type' => 'login',
                'expires_at' => now()->addMinutes(self::OTP_TTL_MINUTES),
                'is_used' => false,
            ]);

            // Dikirim lewat queue agar login tidak menunggu gateway WhatsApp.
            SendWhatsAppOtp::dispatch($otpCode->id, $user->phone_number, $otpRandom);

            AuditLogService::record(
                $user->id,
                'auth.otp_requested',
                'Kode OTP dikirimkan via WhatsApp',
                $request
            );

            return response()->json([
                'status' => true,
                'message' => 'Kode OTP sedang dikirim ke nomor WhatsApp Anda',
                'is_2fa' => true, // Flag untuk memberitahu frontend agar memunculkan form OTP
                'data' => [
                    'user_id' => $user->id,
                    'phone_number' => substr($user->phone_number, 0, 4).'****'.substr($user->phone_number, -3),
                ],
            ]);
        }

        // --- ALUR TANPA 2FA (LANGSUNG LOGIN) ---

        // Track Perangkat Pengguna
        $this->trackDevice($user, $request);

        // Generasi Access Token (JWT) & Refresh Token
        $deviceId = IdentitasPerangkat::id($request);
        $accessToken = $this->accessToken($user, $deviceId);
        $refreshToken = $this->generateRefreshToken($user, $request, $deviceId);

        AuditLogService::record(
            $user->id,
            'auth.login_success',
            'Login berhasil',
            $request,
            $this->jejakPerangkat($request, ['metode' => 'password'])
        );

        // Menggunakan helper respondWithTokens yang sudah Anda buat
        return $this->respondWithTokens($accessToken, $refreshToken->token, $user);
    }

    /**
     * Step 2: Verifikasi OTP -> Menerbitkan Access Token & Refresh Token
     */
    public function verifyOtp(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'otp' => 'required|string|size:6',
        ]);

        // Ambil OTP aktif terbaru, lalu cocokkan dengan hash-nya
        $otpRecord = OtpCode::where('user_id', $request->user_id)
            ->where('type', 'login')
            ->where('is_used', false)
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if (! $otpRecord || ! Hash::check($request->otp, $otpRecord->otp)) {
            if ($otpRecord) {
                $otpRecord->increment('attempts');
                AuditLogService::record($otpRecord->user_id, 'auth.otp_failed', 'Login gagal: kode OTP salah', $request, $this->jejakPerangkat($request));

                // Terlalu banyak salah: OTP hangus, user harus login ulang
                if ($otpRecord->attempts >= self::OTP_MAX_ATTEMPTS) {
                    $otpRecord->update(['is_used' => true]);

                    return response()->json([
                        'status' => false,
                        'message' => 'Terlalu banyak percobaan. Silakan login ulang untuk meminta kode OTP baru.',
                    ], 429);
                }
            }

            return response()->json([
                'status' => false,
                'message' => 'Kode OTP salah atau sudah kadaluwarsa',
            ], 422);
        }

        // Tandai OTP sudah terpakai
        $otpRecord->update(['is_used' => true]);

        $user = User::find($request->user_id);

        // Akun bisa dinonaktifkan di antara login dan verifikasi OTP.
        if (! $user->isActive()) {
            return $this->akunNonaktif();
        }

        if ($this->perangkatDiblokir($user, $request)) {
            return $this->tolakPerangkatDiblokir($user, $request);
        }

        // Track Perangkat Pengguna
        $this->trackDevice($user, $request);

        // Generasi Access Token (JWT) & Refresh Token
        $deviceId = IdentitasPerangkat::id($request);
        $accessToken = $this->accessToken($user, $deviceId);
        $refreshToken = $this->generateRefreshToken($user, $request, $deviceId);

        AuditLogService::record($user->id, 'auth.login_success', 'Login berhasil (verifikasi OTP)', $request, $this->jejakPerangkat($request, ['metode' => 'otp']));

        return $this->respondWithTokens($accessToken, $refreshToken->token, $user);
    }

    /**
     * Step 3: Refresh Access Token menggunakan Refresh Token
     */
    public function refresh(Request $request)
    {
        $request->validate([
            'refresh_token' => 'required|string',
        ]);

        $tokenRecord = RefreshToken::where('token', $request->refresh_token)
            ->where('is_revoked', false)
            ->where('expires_at', '>', now())
            ->first();

        if (! $tokenRecord) {
            return response()->json([
                'status' => false,
                'message' => 'Refresh token tidak valid atau sudah kadaluwarsa',
            ], 401);
        }

        $user = $tokenRecord->user;

        if (! $user->isActive()) {
            $tokenRecord->update(['is_revoked' => true]);

            return $this->akunNonaktif();
        }

        // Rotasi: perangkat mengikuti token lama (IP/user agent bisa berubah di tengah sesi).
        // Token baru dibuat lebih dulu agar access token lama tidak sempat dianggap sesi berakhir.
        $deviceId = $tokenRecord->device_id;
        $newAccessToken = $this->accessToken($user, $deviceId);
        $newRefreshToken = $this->generateRefreshToken($user, $request, $deviceId);
        $tokenRecord->update(['is_revoked' => true, 'last_used_at' => now()]);

        TrustedDevice::query()->where('user_id', $user->id)->where('device_id', $deviceId)
            ->update(['last_active_at' => now(), 'ip_address' => (string) $request->ip()]);

        return $this->respondWithTokens($newAccessToken, $newRefreshToken->token, $user);
    }

    /**
     * Step 4: Logout & Invalidate Tokens
     */
    public function logout(Request $request)
    {
        try {
            JWTAuth::invalidate(JWTAuth::getToken());
        } catch (\Throwable $th) {
            // Abaikan jika token JWT memang sudah kadaluwarsa
        }

        if ($request->has('refresh_token')) {
            RefreshToken::where('token', $request->refresh_token)
                ->update(['is_revoked' => true]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Berhasil logout',
        ]);
    }

    /**
     * Step 5: Ambil Data Pengguna Aktif
     */
    public function me()
    {
        $user = auth('api')->user();

        return response()->json([
            'status' => true,
            'data' => $this->userPayload($user),
        ]);
    }

    /**
     * Helper: Format Output JSON Token
     */
    /** Access token membawa klaim `did` agar EnsureSessionActive bisa mengakhiri sesi per perangkat. */
    protected function accessToken(User $user, string $deviceId): string
    {
        return JWTAuth::claims(['did' => $deviceId])->fromUser($user);
    }

    protected function perangkatDiblokir(User $user, Request $request): bool
    {
        return TrustedDevice::query()
            ->where('user_id', $user->id)
            ->where('device_id', IdentitasPerangkat::id($request))
            ->where('is_trusted', false)
            ->exists();
    }

    protected function tolakPerangkatDiblokir(User $user, Request $request)
    {
        AuditLogService::record($user->id, 'auth.login_blocked', 'Login ditolak: perangkat diblokir', $request, $this->jejakPerangkat($request));

        return response()->json([
            'status' => false,
            'message' => 'Perangkat ini diblokir untuk akun Anda. Hubungi administrator.',
            'error_code' => 'perangkat_diblokir',
        ], 403);
    }

    /** Payload audit login: sidik perangkat (bukan device_id asli). */
    protected function jejakPerangkat(Request $request, array $tambahan = []): array
    {
        return ['perangkat' => IdentitasPerangkat::sidik(IdentitasPerangkat::id($request))] + $tambahan;
    }

    protected function akunNonaktif()
    {
        return response()->json([
            'status' => false,
            'message' => 'Akun Anda telah dinonaktifkan. Hubungi administrator.',
            'error_code' => 'akun_nonaktif',
        ], 403);
    }

    protected function respondWithTokens($accessToken, $refreshToken, $user)
    {
        return response()->json([
            'status' => true,
            'message' => 'Autentikasi berhasil',
            'data' => [
                'user' => $this->userPayload($user),
                'authorization' => [
                    'access_token' => $accessToken,
                    'refresh_token' => $refreshToken,
                    'token_type' => 'bearer',
                    'expires_in' => JWTAuth::factory()->getTTL() * 60,
                ],
            ],
        ]);
    }

    /**
     * Helper: Data user untuk frontend. `role` mengikuti enum Role di frontend;
     * `roles` dipertahankan (array) karena authSlice frontend membacanya.
     */
    protected function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'role' => $user->role?->value,
            'roles' => array_filter([$user->role?->value]),
        ];
    }

    /**
     * Helper Track & Sync Device Pengguna
     */
    protected function trackDevice(User $user, Request $request): TrustedDevice
    {
        // is_trusted hanya diisi saat perangkat baru: perangkat yang diblokir admin tetap diblokir.
        $device = TrustedDevice::firstOrNew([
            'user_id' => $user->id,
            'device_id' => IdentitasPerangkat::id($request),
        ], ['is_trusted' => true]);

        $device->fill([
            'device_name' => IdentitasPerangkat::nama($request),
            'ip_address' => (string) $request->ip(),
            'user_agent' => $request->userAgent(),
            'last_active_at' => now(),
        ])->save();

        return $device;
    }

    /**
     * Helper: Simpan Refresh Token Baru di DB
     */
    protected function generateRefreshToken(User $user, Request $request, string $deviceId): RefreshToken
    {
        return RefreshToken::create([
            'user_id' => $user->id,
            'token' => Str::random(80),
            'device_id' => $deviceId, // TAMBAHKAN INI AGAR TIDAK SQL ERROR
            'expires_at' => now()->addDays(30),
            'is_revoked' => false,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
