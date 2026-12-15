<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Counter;
use App\Models\Service;
use App\Models\User;

/**
 * Manajemen Klinik > Organisasi > Loket Pelayanan (/api/loket-counter): otorisasi, pencarian, papan loket,
 * layanan antrean per loket, urutan, melepas operator, aturan loket pendaftaran terakhir, dan audit.
 */
function lkToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $user = User::factory()->role($role)->create(['username' => 'lk_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

it('membolehkan semua akun aktif membaca tetapi hanya pengelola yang mengubah', function () {
    $this->getJson('/api/loket-counter')->assertUnauthorized();
    $loket = Counter::factory()->create();

    $token = lkToken(UserRole::Pendaftaran);
    $this->withToken($token)->getJson('/api/loket-counter?tipe=Ruang%20Pendaftaran&status=Aktif')->assertOk();
    $this->withToken($token)->getJson('/api/loket-counter/papan')->assertOk();
    $this->withToken($token)->postJson('/api/loket-counter', [])->assertForbidden();
    $this->withToken($token)->putJson("/api/loket-counter/{$loket->id}", [])->assertForbidden();
    $this->withToken($token)->putJson("/api/loket-counter/{$loket->id}/status", ['status' => 'Nonaktif'])->assertForbidden();
    $this->withToken($token)->putJson("/api/loket-counter/{$loket->id}/layanan", ['serviceIds' => []])->assertForbidden();
    $this->withToken($token)->putJson('/api/loket-counter/urutan', ['ids' => [$loket->id]])->assertForbidden();
    $this->withToken($token)->postJson("/api/loket-counter/{$loket->id}/lepas")->assertForbidden();
});

it('mencari loket per kode atau nama', function () {
    Counter::factory()->create(['code' => 'KASIR-01', 'name' => 'Loket Kasir 1', 'tipe' => 'Ruang Kasir']);
    Counter::factory()->create(['code' => 'DAFTAR-01', 'name' => 'Loket Daftar 1']);
    $token = lkToken(UserRole::Kasir);

    $this->withToken($token)->getJson('/api/loket-counter?search=kasir-01')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'KASIR-01');
});

it('membuat loket, menolak menonaktifkan loket pendaftaran terakhir, dan mencatat audit sekali', function () {
    $token = lkToken();

    $this->withToken($token)->postJson('/api/loket-counter', ['code' => 'x', 'nama' => 'Loket X', 'tipe' => 'Ruang Pendaftaran'])
        ->assertUnprocessable()->assertJsonValidationErrors(['code']);
    $id = $this->withToken($token)->postJson('/api/loket-counter', ['code' => 'daftar-1', 'nama' => 'Loket 1', 'tipe' => 'Ruang Pendaftaran'])
        ->assertCreated()->assertJsonPath('code', 'DAFTAR-1')->json('id');

    $this->withToken($token)->putJson("/api/loket-counter/{$id}/status", ['status' => 'Nonaktif'])
        ->assertUnprocessable()->assertJsonValidationErrors(['status']);

    expect(AuditLog::where('action', 'counter.create')->count())->toBe(1);
});

it('menampilkan papan loket dengan layanan & operator, menyimpan layanan dan urutan, serta melepas operator', function () {
    $a = Service::factory()->create(['code' => 'A', 'name' => 'BPJS']);
    $b = Service::factory()->create(['code' => 'B', 'name' => 'Umum']);
    $operator = User::factory()->role(UserRole::Pendaftaran)->create(['name' => 'Rina']);
    $l1 = Counter::factory()->create(['name' => 'Loket 1', 'sort_order' => 2]);
    $l2 = Counter::factory()->create(['name' => 'Loket 2', 'sort_order' => 1, 'claimed_by_user_id' => $operator->id, 'claimed_at' => now()]);
    $l1->services()->attach($a);
    $token = lkToken();

    $res = $this->withToken($token)->getJson('/api/loket-counter/papan')->assertOk();
    expect($res->json('data.0.nama'))->toBe('Loket 2')
        ->and($res->json('data.0.dipakaiOleh.nama'))->toBe('Rina')
        ->and($res->json('data.1.layanan.0.kode'))->toBe('A')
        ->and($res->json('data.1.dilayaniHariIni'))->toBe(0)
        ->and($res->json('ringkasan.dipakai'))->toBe(1)
        ->and($res->json('ringkasan.perTipe')['Ruang Pendaftaran'])->toBe(['total' => 2, 'aktif' => 2])
        ->and($res->json('opsiLayanan'))->toHaveCount(2);

    $this->withToken($token)->putJson("/api/loket-counter/{$l1->id}/layanan", ['serviceIds' => [$b->id, 999]])
        ->assertUnprocessable();
    $this->withToken($token)->putJson("/api/loket-counter/{$l1->id}/layanan", ['serviceIds' => [$a->id, $b->id]])
        ->assertOk()->assertJsonCount(2, 'layanan');

    $this->withToken($token)->putJson('/api/loket-counter/urutan', ['ids' => [$l1->id, $l2->id]])->assertOk();
    expect($l1->fresh()->sort_order)->toBe(1)->and($l2->fresh()->sort_order)->toBe(2);

    $this->withToken($token)->postJson("/api/loket-counter/{$l2->id}/lepas")->assertOk()->assertJsonPath('dipakaiOleh', null);
    expect($l2->fresh()->claimed_by_user_id)->toBeNull();
    $this->withToken($token)->postJson("/api/loket-counter/{$l2->id}/lepas")->assertUnprocessable();

    expect(AuditLog::whereIn('action', ['counter.services.update', 'counter.reorder', 'counter.release'])->count())->toBe(3);
});
