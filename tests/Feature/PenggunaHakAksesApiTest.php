<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Poli;
use App\Models\RefreshToken;
use App\Models\User;

/**
 * Pengguna & Hak Akses (/api/pengguna/*): daftar akun staf, atur peran + penempatan, status akun.
 * Akun nonaktif tidak bisa login dan token lamanya ditolak.
 */
function phLupakanGuard(): void
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
}

function phLogin(User $user): string
{
    phLupakanGuard();
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
    phLupakanGuard();

    return $token;
}

function phAdmin(): array
{
    $admin = User::factory()->admin()->create(['username' => 'ph_admin', 'name' => 'Admin Utama', 'password' => 'rahasia123']);

    return [$admin, phLogin($admin)];
}

function phUnit(string $nama = 'Poli Umum', bool $aktif = true): Poli
{
    return Poli::query()->create(['name' => $nama, 'is_active' => $aktif]);
}

it('menolak tanpa token dan peran selain Superadmin', function () {
    $this->getJson('/api/pengguna')->assertUnauthorized();

    $dokter = User::factory()->role(UserRole::Dokter)->create(['username' => 'ph_dokter', 'password' => 'rahasia123']);
    $token = phLogin($dokter);

    $this->withToken($token)->getJson('/api/pengguna')->assertForbidden();
    $this->withToken($token)->getJson('/api/pengguna/opsi')->assertForbidden();
    $this->withToken($token)->putJson("/api/pengguna/{$dokter->id}/akses", ['profesi' => 'Dokter', 'role' => 'admin'])->assertForbidden();
    $this->withToken($token)->patchJson("/api/pengguna/{$dokter->id}/status", ['aktif' => false])->assertForbidden();
    expect($dokter->fresh()->role)->toBe(UserRole::Dokter);
});

it('menampilkan daftar akun dengan filter status, pencarian, dan tanpa data sensitif', function () {
    [, $token] = phAdmin();
    $unit = phUnit('Poli Gigi');
    User::factory()->role(UserRole::Dokter)->create(['name' => 'drg. Ratna', 'profesi' => 'Dokter Gigi', 'unit_kerja_id' => $unit->id, 'phone_number' => '081234567890']);
    User::factory()->role(UserRole::Farmasi)->create(['name' => 'Apt. Opik', 'is_active' => false]);

    $res = $this->withToken($token)->getJson('/api/pengguna')->assertOk();
    expect($res->json('meta.totalData'))->toBe(2)
        ->and(collect($res->json('data'))->pluck('nama')->all())->toBe(['Admin Utama', 'drg. Ratna']);

    $ratna = collect($res->json('data'))->firstWhere('nama', 'drg. Ratna');
    expect($ratna)->toMatchArray(['profesi' => 'Dokter Gigi', 'unitKerja' => ['id' => $unit->id, 'nama' => 'Poli Gigi'], 'role' => 'dokter', 'roleLabel' => 'Dokter', 'status' => 'aktif'])
        ->and($ratna)->not->toHaveKeys(['password', 'phone_number', 'phoneNumber', 'two_factor_enabled']);

    $this->withToken($token)->getJson('/api/pengguna?status=nonaktif')->assertOk()->assertJsonPath('data.0.nama', 'Apt. Opik')->assertJsonCount(1, 'data');
    $this->withToken($token)->getJson('/api/pengguna?status=semua')->assertOk()->assertJsonPath('meta.totalData', 3);
    $this->withToken($token)->getJson('/api/pengguna?q=gigi')->assertOk()->assertJsonCount(1, 'data');
    $this->withToken($token)->getJson('/api/pengguna?q=farmasi&status=semua')->assertOk()->assertJsonPath('data.0.nama', 'Apt. Opik');
    $this->withToken($token)->getJson('/api/pengguna?status=hapus')->assertUnprocessable()->assertJsonValidationErrors('status');
});

it('memberi opsi peran dan unit kerja aktif', function () {
    [, $token] = phAdmin();
    phUnit('Poli Umum');
    phUnit('Poli Lama', false);

    $res = $this->withToken($token)->getJson('/api/pengguna/opsi')->assertOk();
    expect(collect($res->json('data.role'))->pluck('value')->all())->toBe(['admin', 'dokter', 'admin_sistem', 'pendaftaran', 'farmasi', 'pengadaan', 'perawat', 'kasir'])
        ->and(collect($res->json('data.unitKerja'))->pluck('nama')->all())->toBe(['Poli Umum']);
});

it('mengatur peran dan penempatan dengan audit', function () {
    [$admin, $token] = phAdmin();
    $unit = phUnit('Poli KIA & KB');
    $staf = User::factory()->role(UserRole::Perawat)->create();

    $this->withToken($token)->putJson("/api/pengguna/{$staf->id}/akses", [
        'profesi' => '  Bidan ', 'jabatan' => 'Bidan Pelaksana', 'unitKerjaId' => $unit->id, 'role' => 'farmasi',
    ])->assertOk()->assertJsonPath('data.roleLabel', 'Farmasi')->assertJsonPath('data.unitKerja.nama', 'Poli KIA & KB');

    $staf->refresh();
    expect($staf->role)->toBe(UserRole::Farmasi)->and($staf->profesi)->toBe('Bidan')->and($staf->unit_kerja_id)->toBe($unit->id);

    $log = AuditLog::query()->where('action', 'user.role.update')->sole();
    expect($log->user_id)->toBe($admin->id)
        ->and($log->payload['sebelum']['role'])->toBe('perawat')
        ->and($log->payload['sesudah']['role'])->toBe('farmasi');

    // Jabatan kosong dan tanpa unit = belum ada penempatan.
    $this->withToken($token)->putJson("/api/pengguna/{$staf->id}/akses", ['profesi' => 'Bidan', 'jabatan' => '', 'unitKerjaId' => null, 'role' => 'farmasi'])
        ->assertOk()->assertJsonPath('data.jabatan', null)->assertJsonPath('data.unitKerja', null);
    expect(AuditLog::query()->where('action', 'user.placement.update')->count())->toBe(1);
});

it('memvalidasi input atur akses', function () {
    [, $token] = phAdmin();
    $staf = User::factory()->create();
    $nonaktif = phUnit('Poli Lama', false);

    $this->withToken($token)->putJson("/api/pengguna/{$staf->id}/akses", ['profesi' => '', 'role' => 'kepala', 'unitKerjaId' => 99999])
        ->assertUnprocessable()->assertJsonValidationErrors(['profesi', 'role', 'unitKerjaId']);

    $this->withToken($token)->putJson("/api/pengguna/{$staf->id}/akses", ['profesi' => 'Perawat', 'role' => 'perawat', 'unitKerjaId' => $nonaktif->id])
        ->assertUnprocessable()->assertJsonValidationErrors('unitKerjaId');

    $this->withToken($token)->putJson('/api/pengguna/99999/akses', ['profesi' => 'Perawat', 'role' => 'perawat'])->assertNotFound();
});

it('melarang admin mengubah peran sendiri dan menjaga minimal satu admin aktif', function () {
    [$admin, $token] = phAdmin();

    $this->withToken($token)->putJson("/api/pengguna/{$admin->id}/akses", ['profesi' => 'Staf TI', 'role' => 'perawat'])
        ->assertUnprocessable()->assertJsonValidationErrors('role');
    $this->withToken($token)->putJson("/api/pengguna/{$admin->id}/akses", ['profesi' => 'Staf TI', 'role' => 'admin'])->assertOk();
    $this->withToken($token)->patchJson("/api/pengguna/{$admin->id}/status", ['aktif' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('aktif');

    // Admin lain yang nonaktif tidak dihitung: admin aktif terakhir tetap terlindungi lewat akun lain.
    $adminLain = User::factory()->admin()->create(['is_active' => false]);
    $this->withToken($token)->patchJson("/api/pengguna/{$adminLain->id}/status", ['aktif' => true])->assertOk();
    $this->withToken($token)->putJson("/api/pengguna/{$adminLain->id}/akses", ['profesi' => 'Staf TI', 'role' => 'dokter'])->assertOk();
    expect($admin->fresh()->role)->toBe(UserRole::Admin);
});

it('menonaktifkan akun: login, refresh, dan token lama ditolak; lalu bisa diaktifkan lagi', function () {
    [$admin, $tokenAdmin] = phAdmin();
    $staf = User::factory()->role(UserRole::Perawat)->create(['username' => 'ph_staf', 'password' => 'rahasia123']);

    $login = $this->postJson('/api/auth/login', ['username' => 'ph_staf', 'password' => 'rahasia123'])->assertOk();
    $tokenStaf = $login->json('data.authorization.access_token');
    $refresh = $login->json('data.authorization.refresh_token');
    phLupakanGuard();

    $this->withToken($tokenAdmin)->patchJson("/api/pengguna/{$staf->id}/status", ['aktif' => false])
        ->assertOk()->assertJsonPath('data.status', 'nonaktif');
    phLupakanGuard();

    $staf->refresh();
    expect($staf->is_active)->toBeFalse()->and($staf->nonaktif_by)->toBe($admin->id)
        ->and(RefreshToken::query()->where('user_id', $staf->id)->where('is_revoked', false)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'user.deactivate')->exists())->toBeTrue();

    $this->withToken($tokenStaf)->getJson('/api/auth/me')->assertUnauthorized()->assertJsonPath('error_code', 'akun_nonaktif');
    phLupakanGuard();
    $this->postJson('/api/auth/refresh', ['refresh_token' => $refresh])->assertUnauthorized();
    $this->postJson('/api/auth/login', ['username' => 'ph_staf', 'password' => 'rahasia123'])->assertForbidden()->assertJsonPath('error_code', 'akun_nonaktif');
    phLupakanGuard();

    $this->withToken($tokenAdmin)->patchJson("/api/pengguna/{$staf->id}/status", ['aktif' => true])->assertOk()->assertJsonPath('data.status', 'aktif');
    expect($staf->fresh()->nonaktif_at)->toBeNull();
    phLupakanGuard();
    $this->postJson('/api/auth/login', ['username' => 'ph_staf', 'password' => 'rahasia123'])->assertOk();
});

it('memvalidasi status', function () {
    [, $token] = phAdmin();
    $staf = User::factory()->create();

    $this->withToken($token)->patchJson("/api/pengguna/{$staf->id}/status", [])->assertUnprocessable()->assertJsonValidationErrors('aktif');
});

it('hanya Superadmin yang mengelola pengguna; Admin Sistem tidak', function () {
    $adminSistem = User::factory()->role(UserRole::AdminSistem)->create(['username' => 'ph_adm_sis', 'password' => 'rahasia123']);
    $token = phLogin($adminSistem);
    $staf = User::factory()->create();

    $this->withToken($token)->getJson('/api/pengguna')->assertForbidden();
    $this->withToken($token)->patchJson("/api/pengguna/{$staf->id}/status", ['aktif' => false])->assertForbidden();
    // Admin Sistem tetap mengelola master data.
    $this->withToken($token)->getJson('/api/master-layanan')->assertOk();
});

it('menetapkan peran baru dan labelnya', function () {
    [, $token] = phAdmin();
    $staf = User::factory()->create();

    foreach (['admin_sistem' => 'Admin Sistem', 'pendaftaran' => 'Petugas Pendaftaran', 'pengadaan' => 'Pengelola Pembelian dan Pengadaan', 'kasir' => 'Kasir & Billing', 'admin' => 'Superadmin'] as $role => $label) {
        $this->withToken($token)->putJson("/api/pengguna/{$staf->id}/akses", ['profesi' => 'Staf', 'role' => $role])
            ->assertOk()->assertJsonPath('data.roleLabel', $label);
    }
});

it('menerapkan matriks hak akses peran baru', function (UserRole $role, array $boleh, array $ditolak) {
    $user = User::factory()->role($role)->create(['username' => 'ph_'.$role->value, 'password' => 'rahasia123']);
    $token = phLogin($user);

    foreach ($boleh as $url) {
        $this->withToken($token)->getJson($url)->assertOk();
    }
    foreach ($ditolak as $url) {
        $this->withToken($token)->getJson($url)->assertForbidden();
    }
})->with([
    'petugas pendaftaran' => [UserRole::Pendaftaran, ['/api/patients', '/api/appointments', '/api/master-layanan'], ['/api/master-farmasi/produk', '/api/pengguna']],
    'kasir & billing' => [UserRole::Kasir, ['/api/patients', '/api/master-layanan', '/api/master-farmasi/tarif'], ['/api/appointments', '/api/pengguna']],
    'pengadaan' => [UserRole::Pengadaan, ['/api/master-farmasi/produk', '/api/master-layanan'], ['/api/patients', '/api/pengguna']],
]);
