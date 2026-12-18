<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Payer;
use App\Models\User;

/** Organisasi > Unit & Poli > Master penjamin (/api/master-penjamin). Tiga penjamin bawaan dibuat migration. */
function mpjToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $user = User::factory()->role($role)->create(['username' => 'mpj_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

it('membuka daftar untuk akun aktif dan membatasi perubahan ke pengelola', function () {
    $this->getJson('/api/master-penjamin')->assertUnauthorized();

    $token = mpjToken(UserRole::Kasir);
    $this->withToken($token)->getJson('/api/master-penjamin')->assertOk()
        ->assertJsonPath('ringkasan.total', 3)
        ->assertJsonCount(3, 'opsiJenisTarif');
    $this->withToken($token)->postJson('/api/master-penjamin', ['kode' => 'X1', 'nama' => 'X', 'jenisTarif' => 'umum'])->assertForbidden();
    $this->withToken($token)->deleteJson('/api/master-penjamin/'.Payer::first()->id)->assertForbidden();
});

it('menambah, mengubah, menonaktifkan, dan menghapus penjamin dengan aturan minimal satu aktif per jenis tarif', function () {
    $token = mpjToken(UserRole::AdminSistem);
    $bpjs = Payer::where('kode', 'BPJS')->first();

    $this->withToken($token)->postJson('/api/master-penjamin', ['kode' => 'bpjs', 'nama' => 'BPJS Kesehatan', 'jenisTarif' => 'gratis'])
        ->assertUnprocessable()->assertJsonValidationErrors(['kode', 'nama', 'jenisTarif']);

    $id = $this->withToken($token)->postJson('/api/master-penjamin', ['kode' => 'mandiri inhealth', 'nama' => 'Mandiri Inhealth', 'jenisTarif' => 'asuransi'])
        ->assertCreated()->assertJsonPath('data.kode', 'MANDIRI_INHEALTH')->assertJsonPath('data.jenisTarifLabel', 'Asuransi')->json('data.id');

    // Kode tidak bisa diubah.
    $this->withToken($token)->putJson("/api/master-penjamin/{$id}", ['kode' => 'LAIN', 'nama' => 'Mandiri Inhealth (Askes)', 'jenisTarif' => 'asuransi'])
        ->assertOk()->assertJsonPath('data.kode', 'MANDIRI_INHEALTH');

    // BPJS satu-satunya penjamin aktif bertarif bpjs: tidak bisa dinonaktifkan, dihapus, atau dipindah jenis tarifnya.
    $this->withToken($token)->patchJson("/api/master-penjamin/{$bpjs->id}/status", ['aktif' => false])->assertUnprocessable();
    $this->withToken($token)->deleteJson("/api/master-penjamin/{$bpjs->id}")->assertUnprocessable();
    $this->withToken($token)->putJson("/api/master-penjamin/{$bpjs->id}", ['nama' => 'BPJS Kesehatan', 'jenisTarif' => 'umum'])->assertUnprocessable();

    // Asuransi punya dua penjamin aktif: boleh dinonaktifkan lalu dihapus.
    $this->withToken($token)->patchJson("/api/master-penjamin/{$id}/status", ['aktif' => false])->assertOk()->assertJsonPath('data.status', 'nonaktif');
    $this->withToken($token)->getJson('/api/master-penjamin?status=nonaktif')->assertJsonPath('meta.totalData', 1);
    $this->withToken($token)->deleteJson("/api/master-penjamin/{$id}")->assertOk();

    expect(Payer::count())->toBe(3)
        ->and(AuditLog::where('action', 'like', 'payer.%')->orderBy('id')->pluck('action')->all())
        ->toBe(['payer.create', 'payer.update', 'payer.deactivate', 'payer.delete']);
});
