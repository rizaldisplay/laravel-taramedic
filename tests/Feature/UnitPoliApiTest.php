<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Counter;
use App\Models\Doctor;
use App\Models\Poli;
use App\Models\User;

/**
 * Manajemen Klinik > Organisasi > Unit & Poli (/api/unit-poli): otorisasi, ringkasan per jenis,
 * keterkaitan, ekspor & impor CSV, aturan nonaktif, dan audit.
 */
function upToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $user = User::factory()->role($role)->create(['username' => 'up_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function upPoli(array $o = []): Poli
{
    static $n = 0;
    $n++;

    return Poli::create([...['kode' => 'UJI-'.$n, 'name' => 'Unit Uji '.$n, 'jenis' => 'Poli', 'untuk_antrean' => true, 'is_active' => true], ...$o]);
}

it('membolehkan semua akun aktif membaca tetapi hanya pengelola yang mengubah', function () {
    $this->getJson('/api/unit-poli')->assertUnauthorized();
    $poli = upPoli();

    $token = upToken(UserRole::Perawat);
    $this->withToken($token)->getJson('/api/unit-poli')->assertOk();
    $this->withToken($token)->getJson('/api/unit-poli/options')->assertOk();
    $this->withToken($token)->postJson('/api/unit-poli', [])->assertForbidden();
    $this->withToken($token)->putJson("/api/unit-poli/{$poli->id}", [])->assertForbidden();
    $this->withToken($token)->putJson("/api/unit-poli/{$poli->id}/status", ['status' => 'Nonaktif'])->assertForbidden();
    $this->withToken($token)->postJson('/api/unit-poli/import', ['rows' => [['kode' => 'X1']]])->assertForbidden();
});

it('membuat, mengubah, menonaktifkan unit dan mencatat audit', function () {
    $token = upToken();

    $this->withToken($token)->postJson('/api/unit-poli', ['kode' => 'poli-anak', 'nama' => '', 'jenis' => 'Poli', 'untukAntrean' => true])
        ->assertUnprocessable()->assertJsonValidationErrors(['nama']);

    $id = $this->withToken($token)->postJson('/api/unit-poli', ['kode' => 'poli-anak', 'nama' => 'Poli Anak', 'jenis' => 'Poli', 'untukAntrean' => true])
        ->assertCreated()->assertJsonPath('kode', 'POLI-ANAK')->json('id');

    $this->withToken($token)->putJson("/api/unit-poli/{$id}", ['kode' => 'POLI-ANAK', 'nama' => 'Poli Anak & Remaja', 'jenis' => 'Poli', 'untukAntrean' => false])
        ->assertOk()->assertJsonPath('nama', 'Poli Anak & Remaja')->assertJsonPath('status', 'Aktif');

    // Masih ada dokter aktif: tidak bisa dinonaktifkan.
    $dokter = Doctor::create(['name' => 'dr. Uji', 'poli_id' => $id, 'is_active' => true]);
    $this->withToken($token)->putJson("/api/unit-poli/{$id}/status", ['status' => 'Nonaktif'])
        ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $dokter->update(['is_active' => false]);
    $this->withToken($token)->putJson("/api/unit-poli/{$id}/status", ['status' => 'Nonaktif'])->assertOk()->assertJsonPath('status', 'Nonaktif');

    expect(AuditLog::where('action', 'like', 'unit_poli.%')->orderBy('id')->pluck('action')->all())
        ->toBe(['unit_poli.create', 'unit_poli.update', 'unit_poli.deactivate']);
});

it('memberi ringkasan per jenis dan keterkaitan unit', function () {
    $token = upToken(UserRole::AdminSistem);
    $poli = upPoli(['jenis' => 'Poli']);
    upPoli(['jenis' => 'Penunjang', 'is_active' => false]);
    Doctor::create(['name' => 'dr. Satu', 'poli_id' => $poli->id, 'is_active' => true]);
    Counter::factory()->create(['name' => 'Loket Poli', 'poli_id' => $poli->id]);
    User::factory()->role(UserRole::Perawat)->create(['unit_kerja_id' => $poli->id]);

    $r = $this->withToken($token)->getJson('/api/unit-poli?perPage=10')->assertOk();
    expect($r->json('ringkasan.perJenis.Poli'))->toBe(['total' => 1, 'aktif' => 1])
        ->and($r->json('ringkasan.perJenis.Penunjang'))->toBe(['total' => 1, 'aktif' => 0])
        ->and($r->json('ringkasan.total'))->toBe(2);

    $this->withToken($token)->getJson("/api/unit-poli/{$poli->id}/keterkaitan")->assertOk()
        ->assertJsonPath('data.dokter.0.nama', 'dr. Satu')
        ->assertJsonPath('data.loket.0.nama', 'Loket Poli')
        ->assertJsonPath('data.akunStaf', 1);
});

it('mengekspor CSV dan mengimpor dengan upsert per kode serta laporan baris gagal', function () {
    $token = upToken();
    upPoli(['kode' => 'LAB', 'name' => 'Laboratorium', 'jenis' => 'Penunjang']);

    $csv = $this->withToken($token)->get('/api/unit-poli/ekspor?jenis=Penunjang')->assertOk()->streamedContent();
    expect($csv)->toContain('kode,nama,jenis,deskripsi,untuk_antrean,status')->toContain('LAB,Laboratorium,Penunjang');

    $hasil = $this->withToken($token)->postJson('/api/unit-poli/import', ['rows' => [
        ['kode' => 'lab', 'nama' => '', 'jenis' => '', 'deskripsi' => 'Lab klinik', 'untuk_antrean' => 'tidak', 'status' => ''],
        ['kode' => 'RANAP', 'nama' => 'Rawat Inap', 'jenis' => 'rawat inap', 'untuk_antrean' => 'ya', 'status' => 'aktif'],
        ['kode' => 'X', 'nama' => 'Kode pendek', 'jenis' => 'Poli'],
        ['kode' => 'BARU-2', 'nama' => 'Unit Aneh', 'jenis' => 'Kantin'],
    ]])->assertOk()->json('data');

    expect($hasil['dibuat'])->toBe(1)->and($hasil['diubah'])->toBe(1)
        ->and(collect($hasil['gagal'])->pluck('baris')->all())->toBe([4, 5]);

    $lab = Poli::where('kode', 'LAB')->first();
    expect($lab->name)->toBe('Laboratorium')->and($lab->deskripsi)->toBe('Lab klinik')->and($lab->untuk_antrean)->toBeFalse()
        ->and(Poli::where('kode', 'RANAP')->first()->jenis->value)->toBe('Rawat Inap');

    $this->withToken($token)->postJson('/api/unit-poli/import', ['rows' => []])->assertUnprocessable();
});

it('menyimpan pengaturan unit dan menugaskan serta melepas akun staf', function () {
    $poli = upPoli();
    $token = upToken(UserRole::AdminSistem);
    $kasir = User::factory()->role(UserRole::Kasir)->create(['username' => 'kasir_unit']);
    $superadmin = User::factory()->role(UserRole::Admin)->create(['username' => 'sa_unit']);

    $this->withToken($token)->getJson("/api/unit-poli/{$poli->id}/pengaturan")->assertOk()
        ->assertJsonPath('data.modeLayanan', 'hybrid')->assertJsonPath('data.kuotaHarian', null)
        ->assertJsonCount(3, 'opsiMode');

    $this->withToken($token)->putJson("/api/unit-poli/{$poli->id}/pengaturan", ['modeLayanan' => 'antre', 'kuotaHarian' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['modeLayanan', 'kuotaHarian']);
    $this->withToken($token)->putJson("/api/unit-poli/{$poli->id}/pengaturan", ['modeLayanan' => 'walk_in', 'kuotaHarian' => 40])
        ->assertOk()->assertJsonPath('data.modeLayanan', 'walk_in')->assertJsonPath('data.kuotaHarian', 40);
    $this->withToken($token)->putJson("/api/unit-poli/{$poli->id}/pengaturan", ['modeLayanan' => 'walk_in', 'kuotaHarian' => ''])
        ->assertOk()->assertJsonPath('data.kuotaHarian', null);

    expect(collect($this->withToken($token)->getJson('/api/unit-poli/petugas-tersedia?q=kasir')->json('data'))->pluck('username')->all())->toBe(['kasir_unit']);

    $this->withToken($token)->postJson("/api/unit-poli/{$poli->id}/petugas", ['userId' => $kasir->id])->assertOk()->assertJsonPath('data.unitKerjaId', $poli->id);
    // Admin Sistem tidak boleh memindahkan akun Superadmin.
    $this->withToken($token)->postJson("/api/unit-poli/{$poli->id}/petugas", ['userId' => $superadmin->id])->assertForbidden();
    $this->withToken($token)->getJson("/api/unit-poli/{$poli->id}/pengaturan")->assertJsonPath('data.petugas.0.username', 'kasir_unit');

    $this->withToken($token)->deleteJson("/api/unit-poli/{$poli->id}/petugas/{$kasir->id}")->assertOk();
    $this->withToken($token)->deleteJson("/api/unit-poli/{$poli->id}/petugas/{$kasir->id}")->assertUnprocessable();
    expect($kasir->refresh()->unit_kerja_id)->toBeNull()
        ->and(AuditLog::where('action', 'user.placement.update')->count())->toBe(2)
        ->and(AuditLog::where('action', 'unit_poli.settings.update')->count())->toBe(2);
});

it('menolak perawat mengubah pengaturan unit', function () {
    $poli = upPoli();
    $token = upToken(UserRole::Perawat);
    $this->withToken($token)->getJson("/api/unit-poli/{$poli->id}/pengaturan")->assertOk();
    $this->withToken($token)->putJson("/api/unit-poli/{$poli->id}/pengaturan", ['modeLayanan' => 'walk_in'])->assertForbidden();
    $this->withToken($token)->getJson('/api/unit-poli/petugas-tersedia')->assertForbidden();
});
