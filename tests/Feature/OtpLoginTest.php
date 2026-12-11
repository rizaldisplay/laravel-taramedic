<?php

use App\Enums\UserRole;
use App\Jobs\SendWhatsAppOtp;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function otpUser(): User
{
    return User::factory()->role(UserRole::Admin)->create([
        'username' => 'admin_otp',
        'password' => 'rahasia123',
        'phone_number' => '6281200000001',
        'two_factor_enabled' => true,
    ]);
}

function requestOtp(User $user): string
{
    $otp = null;
    Queue::fake();

    test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->assertOk()
        ->assertJsonPath('is_2fa', true);

    Queue::assertPushed(SendWhatsAppOtp::class, function (SendWhatsAppOtp $job) use (&$otp) {
        $otp = $job->otp;

        return true;
    });

    return $otp;
}

it('queues the WhatsApp OTP instead of sending it inside the login request', function () {
    Http::fake();
    $user = otpUser();

    $otp = requestOtp($user);

    Http::assertNothingSent();
    expect($otp)->toMatch('/^\d{6}$/');

    $stored = OtpCode::query()->where('user_id', $user->id)->sole();
    expect($stored->otp)->not->toBe($otp); // disimpan sebagai hash
});

it('logs in with the correct OTP and rejects reuse', function () {
    $user = otpUser();
    $otp = requestOtp($user);

    test()->postJson('/api/auth/verify-otp', ['user_id' => $user->id, 'otp' => $otp])
        ->assertOk()
        ->assertJsonPath('data.user.role', 'admin');

    test()->postJson('/api/auth/verify-otp', ['user_id' => $user->id, 'otp' => $otp])
        ->assertStatus(422);
});

it('burns the OTP after too many wrong attempts', function () {
    $user = otpUser();
    $otp = requestOtp($user);
    $wrong = $otp === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $_) {
        test()->postJson('/api/auth/verify-otp', ['user_id' => $user->id, 'otp' => $wrong])->assertStatus(422);
    }

    test()->postJson('/api/auth/verify-otp', ['user_id' => $user->id, 'otp' => $wrong])->assertStatus(429);

    // Kode benar pun tidak berlaku lagi
    test()->postJson('/api/auth/verify-otp', ['user_id' => $user->id, 'otp' => $otp])->assertStatus(422);
});

it('sends through Fonnte when the job runs', function () {
    config(['services.fonnte.key' => 'test-token']);
    Http::fake(['api.fonnte.com/*' => Http::response(['status' => true])]);
    $user = otpUser();
    $otp = requestOtp($user);
    $otpCode = OtpCode::query()->where('user_id', $user->id)->sole();

    (new SendWhatsAppOtp($otpCode->id, $user->phone_number, $otp))->handle(app(WhatsAppService::class));

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'test-token')
        && $request['target'] === $user->phone_number
        && str_contains($request['message'], $otp));
});

it('throws so the queue retries when the gateway fails', function () {
    config(['services.fonnte.key' => 'test-token']);
    Http::fake(['api.fonnte.com/*' => Http::response([], 500)]);
    $user = otpUser();
    $otp = requestOtp($user);
    $otpCode = OtpCode::query()->where('user_id', $user->id)->sole();

    (new SendWhatsAppOtp($otpCode->id, $user->phone_number, $otp))->handle(app(WhatsAppService::class));
})->throws(RuntimeException::class);

it('skips sending when the OTP is no longer valid', function () {
    Http::fake();
    $user = otpUser();
    $otp = requestOtp($user);
    $otpCode = OtpCode::query()->where('user_id', $user->id)->sole();
    $otpCode->update(['is_used' => true]);

    (new SendWhatsAppOtp($otpCode->id, $user->phone_number, $otp))->handle(app(WhatsAppService::class));

    Http::assertNothingSent();
});

it('refuses 2FA login when the account has no phone number', function () {
    $user = otpUser();
    $user->update(['phone_number' => null]);

    test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->assertStatus(422);
});
