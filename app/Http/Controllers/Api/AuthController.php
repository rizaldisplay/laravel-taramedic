<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendWhatsAppOtp;
use App\Models\OtpCode;
use App\Models\RefreshToken;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\AuditLogService;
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
            return response()->json([
                'status' => false,
                'message' => 'Username atau password salah',
            ], 401);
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
        $accessToken = JWTAuth::fromUser($user);
        $refreshToken = $this->generateRefreshToken($user, $request);

        AuditLogService::record(
            $user->id,
            'auth.login_success',
            'User berhasil login (Tanpa 2FA)',
            $request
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

        // Track Perangkat Pengguna
        $this->trackDevice($user, $request);

        // Generasi Access Token (JWT) & Refresh Token
        $accessToken = JWTAuth::fromUser($user);
        $refreshToken = $this->generateRefreshToken($user, $request);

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

        // Token Rotation: Invalidate token lama
        $tokenRecord->update(['is_revoked' => true]);

        // Buat pasangan token baru
        $user = $tokenRecord->user;
        $newAccessToken = JWTAuth::fromUser($user);
        $newRefreshToken = $this->generateRefreshToken($user, $request);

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
        // Parameter device_id dikirim via Header atau Body (misal: UUID device dari mobile app/frontend)
        $deviceId = $request->header('X-Device-Id') ?? md5($request->userAgent().$request->ip());
        $deviceName = $request->header('X-Device-Name') ?? $request->userAgent();

        return TrustedDevice::updateOrCreate(
            [
                'user_id' => $user->id,
                'device_id' => $deviceId,
            ],
            [
                'device_name' => Str::limit($deviceName, 100),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'is_trusted' => true,
                'last_active_at' => now(),
            ]
        );
    }

    /**
     * Helper: Simpan Refresh Token Baru di DB
     */
    protected function generateRefreshToken(User $user, Request $request): RefreshToken
    {
        // Ambil device_id dengan logika yang sama dengan trackDevice()
        $deviceId = $request->header('X-Device-Id') ?? md5($request->userAgent().$request->ip());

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
