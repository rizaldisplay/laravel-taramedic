<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\RefreshToken;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\Perangkat\IdentitasPerangkat;
use App\Support\Perangkat\UserAgent;
use Illuminate\Testing\TestResponse;

/**
 * Pengaturan > Manajemen Perangkat Pegawai (/api/perangkat-pegawai/*): perangkat, sesi aktif,
 * riwayat login, audit; akhiri sesi & blokir perangkat ditegakkan di setiap request.
 */
const PP_UA_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const PP_UA_ANDROID = 'Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

function ppLupakan(): void
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
}

function ppUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'password' => 'rahasia123']);
}

/** @return TestResponse */
function ppLoginRaw(User $user, string $device, string $ua = PP_UA_CHROME, string $password = 'rahasia123')
{
    ppLupakan();
    $res = test()->withHeaders(['X-Device-Id' => $device, 'User-Agent' => $ua])
        ->postJson('/api/auth/login', ['username' => $user->username, 'password' => $password]);
    ppLupakan();

    return $res;
}

/** @return array{access: string, refresh: string} */
function ppLogin(User $user, string $device, string $ua = PP_UA_CHROME): array
{
    $res = ppLoginRaw($user, $device, $ua)->assertOk();

    return ['access' => $res->json('data.authorization.access_token'), 'refresh' => $res->json('data.authorization.refresh_token')];
}

function ppGet(string $token, string $url)
{
    ppLupakan();
    $res = test()->withToken($token)->getJson($url);
    ppLupakan();

    return $res;
}

it('menolak tanpa token dan peran yang tidak berhak', function () {
    $this->getJson('/api/perangkat-pegawai/ringkasan')->assertUnauthorized();

    foreach ([UserRole::Dokter, UserRole::Kasir, UserRole::Pendaftaran] as $role) {
        $t = ppLogin(ppUser($role, 'pp_'.$role->value), 'dev-'.$role->value.'-0001');
        ppGet($t['access'], '/api/perangkat-pegawai/ringkasan')->assertForbidden();
        ppGet($t['access'], '/api/perangkat-pegawai/perangkat')->assertForbidden();
    }

    $t = ppLogin(ppUser(UserRole::AdminSistem, 'pp_sistem'), 'dev-sistem-0001');
    ppGet($t['access'], '/api/perangkat-pegawai/ringkasan')->assertOk();
});

it('mencatat perangkat & sesi saat login dan menampilkannya tanpa device_id asli', function () {
    $admin = ppUser(UserRole::Admin, 'pp_admin');
    $staf = ppUser(UserRole::Perawat, 'pp_perawat');
    ppLogin($staf, 'hp-perawat-0001', PP_UA_ANDROID);
    $t = ppLogin($admin, 'pc-admin-00001');

    $res = ppGet($t['access'], '/api/perangkat-pegawai/perangkat?q=perawat')->assertOk()
        ->assertJsonPath('meta.totalData', 1)
        ->assertJsonPath('data.0.jenis', 'ponsel')
        ->assertJsonPath('data.0.os', 'Android 14')
        ->assertJsonPath('data.0.peramban', 'Chrome 131')
        ->assertJsonPath('data.0.status', 'aktif')
        ->assertJsonPath('data.0.jumlahSesi', 1)
        ->assertJsonPath('data.0.perangkatSaya', false)
        ->assertJsonPath('data.0.sidik', IdentitasPerangkat::sidik('hp-perawat-0001'));
    expect($res->getContent())->not->toContain('hp-perawat-0001');

    ppGet($t['access'], '/api/perangkat-pegawai/perangkat?q=admin')->assertJsonPath('data.0.perangkatSaya', true);

    ppGet($t['access'], '/api/perangkat-pegawai/ringkasan')->assertOk()
        ->assertJsonPath('data.perangkatTerdaftar', 2)
        ->assertJsonPath('data.sesiAktif', 2)
        ->assertJsonPath('data.pegawaiDaring', 2)
        ->assertJsonPath('data.loginBerhasilHariIni', 2);

    $sesi = ppGet($t['access'], '/api/perangkat-pegawai/sesi')->assertOk()->assertJsonPath('meta.totalData', 2);
    expect($sesi->getContent())->not->toContain($t['refresh']);
});

it('mengakhiri sesi pegawai: access token & refresh token langsung tidak berlaku', function () {
    $admin = ppUser(UserRole::Admin, 'pp_admin');
    $staf = ppUser(UserRole::Kasir, 'pp_kasir');
    $s = ppLogin($staf, 'pc-kasir-00001');
    $t = ppLogin($admin, 'pc-admin-00001');

    ppGet($s['access'], '/api/auth/me')->assertOk();

    $id = RefreshToken::where('user_id', $staf->id)->where('is_revoked', false)->value('id');
    ppLupakan();
    $this->withToken($t['access'])->deleteJson("/api/perangkat-pegawai/sesi/{$id}")->assertOk();

    ppGet($s['access'], '/api/auth/me')->assertUnauthorized()->assertJsonPath('error_code', 'sesi_berakhir');
    ppLupakan();
    $this->postJson('/api/auth/refresh', ['refresh_token' => $s['refresh']])->assertUnauthorized();

    expect(AuditLog::where('action', 'device.session.end')->where('user_id', $admin->id)->exists())->toBeTrue();
    ppGet($t['access'], '/api/perangkat-pegawai/audit')->assertOk()->assertJsonPath('data.0.aksiLabel', 'Sesi diakhiri')
        ->assertJsonPath('data.0.target.username', 'pp_kasir');
});

it('tidak bisa mengakhiri sesi sendiri lewat menu admin', function () {
    $admin = ppUser(UserRole::Admin, 'pp_admin');
    $t = ppLogin($admin, 'pc-admin-00001');
    $id = RefreshToken::where('user_id', $admin->id)->value('id');

    ppLupakan();
    $this->withToken($t['access'])->deleteJson("/api/perangkat-pegawai/sesi/{$id}")->assertUnprocessable()->assertJsonValidationErrors('sesi');
    ppLupakan();
    $this->withToken($t['access'])->deleteJson('/api/perangkat-pegawai/sesi/999999')->assertUnprocessable();
});

it('memblokir perangkat: login dari perangkat itu ditolak, perangkat lain tetap bisa', function () {
    $admin = ppUser(UserRole::Admin, 'pp_admin');
    $staf = ppUser(UserRole::Farmasi, 'pp_farmasi');
    $s = ppLogin($staf, 'hp-farmasi-0001', PP_UA_ANDROID);
    $t = ppLogin($admin, 'pc-admin-00001');
    $device = TrustedDevice::where('user_id', $staf->id)->firstOrFail();

    ppLupakan();
    $this->withToken($t['access'])->patchJson("/api/perangkat-pegawai/perangkat/{$device->id}/status", ['diblokir' => true])->assertOk();

    ppGet($s['access'], '/api/auth/me')->assertUnauthorized();
    ppLoginRaw($staf, 'hp-farmasi-0001', PP_UA_ANDROID)->assertForbidden()->assertJsonPath('error_code', 'perangkat_diblokir');
    expect(AuditLog::where('action', 'auth.login_blocked')->where('user_id', $staf->id)->exists())->toBeTrue();
    expect(TrustedDevice::find($device->id)->is_trusted)->toBeFalse();

    ppLogin($staf, 'pc-farmasi-0002');

    ppGet($t['access'], '/api/perangkat-pegawai/perangkat?status=diblokir')->assertJsonPath('meta.totalData', 1);
    ppGet($t['access'], '/api/perangkat-pegawai/riwayat-login?hasil=diblokir')->assertJsonPath('meta.totalData', 1)
        ->assertJsonPath('data.0.hasil', 'diblokir');

    ppLupakan();
    $this->withToken($t['access'])->patchJson("/api/perangkat-pegawai/perangkat/{$device->id}/status", ['diblokir' => false])->assertOk();
    ppLogin($staf, 'hp-farmasi-0001', PP_UA_ANDROID);
    expect(AuditLog::whereIn('action', ['device.block', 'device.unblock'])->count())->toBe(2);
});

it('menolak memblokir perangkat sendiri dan Admin Sistem tidak bisa menyentuh perangkat Superadmin', function () {
    $super = ppUser(UserRole::Admin, 'pp_super');
    $sistem = ppUser(UserRole::AdminSistem, 'pp_sistem');
    ppLogin($super, 'pc-super-00001');
    $t = ppLogin($sistem, 'pc-sistem-0001');

    $milikSuper = TrustedDevice::where('user_id', $super->id)->firstOrFail();
    $milikSendiri = TrustedDevice::where('user_id', $sistem->id)->firstOrFail();

    ppLupakan();
    $this->withToken($t['access'])->patchJson("/api/perangkat-pegawai/perangkat/{$milikSuper->id}/status", ['diblokir' => true])->assertForbidden();
    ppLupakan();
    $this->withToken($t['access'])->deleteJson('/api/perangkat-pegawai/sesi/'.RefreshToken::where('user_id', $super->id)->value('id'))->assertForbidden();
    ppLupakan();
    $this->withToken($t['access'])->patchJson("/api/perangkat-pegawai/perangkat/{$milikSendiri->id}/status", ['diblokir' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('diblokir');
    ppLupakan();
    $this->withToken($t['access'])->patchJson("/api/perangkat-pegawai/perangkat/{$milikSendiri->id}/status", ['diblokir' => 'ya'])
        ->assertUnprocessable();
});

it('mencatat login gagal hanya untuk akun yang ada', function () {
    $admin = ppUser(UserRole::Admin, 'pp_admin');
    $staf = ppUser(UserRole::Dokter, 'pp_dokter');

    ppLoginRaw($staf, 'pc-dokter-0001', PP_UA_CHROME, 'salah-sekali')->assertUnauthorized();
    ppLupakan();
    $this->postJson('/api/auth/login', ['username' => 'tidak_ada', 'password' => 'x'])->assertUnauthorized();

    $t = ppLogin($admin, 'pc-admin-00001');
    ppGet($t['access'], '/api/perangkat-pegawai/riwayat-login?hasil=gagal')->assertOk()
        ->assertJsonPath('meta.totalData', 1)
        ->assertJsonPath('data.0.pengguna.username', 'pp_dokter')
        ->assertJsonPath('data.0.perangkat.sidik', IdentitasPerangkat::sidik('pc-dokter-0001'));
    expect(AuditLog::whereNull('user_id')->where('action', 'like', 'auth.%')->count())->toBe(0);
    ppGet($t['access'], '/api/perangkat-pegawai/ringkasan')->assertJsonPath('data.loginGagalHariIni', 1);
});

it('memvalidasi filter', function () {
    $t = ppLogin(ppUser(UserRole::Admin, 'pp_admin'), 'pc-admin-00001');

    ppGet($t['access'], '/api/perangkat-pegawai/perangkat?status=hilang')->assertUnprocessable()->assertJsonValidationErrors('status');
    ppGet($t['access'], '/api/perangkat-pegawai/riwayat-login?dari=2026-12-10&sampai=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('sampai');
    ppGet($t['access'], '/api/perangkat-pegawai/riwayat-login?hasil=entah')->assertUnprocessable();
});

it('rotasi refresh token mempertahankan perangkat walau IP/user agent berubah', function () {
    $staf = ppUser(UserRole::Perawat, 'pp_perawat');
    $s = ppLogin($staf, 'hp-perawat-0001', PP_UA_ANDROID);

    ppLupakan();
    $baru = $this->withHeaders(['User-Agent' => PP_UA_CHROME])->postJson('/api/auth/refresh', ['refresh_token' => $s['refresh']])->assertOk();

    expect(RefreshToken::where('user_id', $staf->id)->where('is_revoked', false)->pluck('device_id')->all())->toBe(['hp-perawat-0001']);
    ppGet($baru->json('data.authorization.access_token'), '/api/auth/me')->assertOk();
});

it('mengabaikan X-Device-Id yang tidak wajar', function () {
    $staf = ppUser(UserRole::Perawat, 'pp_perawat');
    ppLogin($staf, str_repeat('x', 300));

    expect(TrustedDevice::where('user_id', $staf->id)->value('device_id'))->toHaveLength(32);
});

it('mengurai user agent umum', function () {
    expect(UserAgent::parse(PP_UA_CHROME))->toMatchArray(['jenis' => 'desktop', 'os' => 'Windows 10/11', 'peramban' => 'Chrome 131'])
        ->and(UserAgent::parse('Mozilla/5.0 (iPad; CPU OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.2 Mobile/15E148 Safari/604.1'))
        ->toMatchArray(['jenis' => 'tablet', 'os' => 'iOS 17.2', 'peramban' => 'Safari 17'])
        ->and(UserAgent::parse(null)['nama'])->toBe('Perangkat tidak dikenal');
});
