<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Poli;
use App\Models\ServiceLocation;
use App\Models\User;

/**
 * Manajemen Klinik > Organisasi > Lokasi Pelayanan (/api/lokasi-pelayanan): otorisasi, denah, ringkasan per tipe,
 * keterkaitan, ekspor & impor CSV berjenjang, aturan nonaktif, dan audit.
 */
function lpToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $user = User::factory()->role($role)->create(['username' => 'lp_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function lpLokasi(array $o = []): ServiceLocation
{
    static $n = 0;
    $n++;

    return ServiceLocation::create([...['kode' => 'LOK-'.$n, 'name' => 'Lokasi Uji '.$n, 'tipe' => 'Ruang', 'is_active' => true], ...$o]);
}

it('membolehkan semua akun aktif membaca tetapi hanya pengelola yang mengubah', function () {
    $this->getJson('/api/lokasi-pelayanan')->assertUnauthorized();
    $this->getJson('/api/lokasi-pelayanan/pohon')->assertUnauthorized();
    $l = lpLokasi();

    $token = lpToken(UserRole::Perawat);
    $this->withToken($token)->getJson('/api/lokasi-pelayanan')->assertOk();
    $this->withToken($token)->getJson('/api/lokasi-pelayanan/pohon')->assertOk();
    $this->withToken($token)->getJson("/api/lokasi-pelayanan/{$l->id}/keterkaitan")->assertOk();
    $this->withToken($token)->postJson('/api/lokasi-pelayanan', [])->assertForbidden();
    $this->withToken($token)->putJson("/api/lokasi-pelayanan/{$l->id}", [])->assertForbidden();
    $this->withToken($token)->putJson("/api/lokasi-pelayanan/{$l->id}/status", ['status' => 'Nonaktif'])->assertForbidden();
    $this->withToken($token)->postJson('/api/lokasi-pelayanan/import', ['rows' => [['kode' => 'X1']]])->assertForbidden();
});

it('membuat lokasi berjenjang, menolak nonaktif induk yang masih punya turunan aktif, dan mencatat audit sekali', function () {
    $token = lpToken();

    $this->withToken($token)->postJson('/api/lokasi-pelayanan', ['kode' => 'gd', 'nama' => '', 'tipe' => 'Gedung'])
        ->assertUnprocessable()->assertJsonValidationErrors(['nama']);

    $gedung = $this->withToken($token)->postJson('/api/lokasi-pelayanan', ['kode' => 'gd-utama', 'nama' => 'Gedung Utama', 'tipe' => 'Gedung'])
        ->assertCreated()->assertJsonPath('kode', 'GD-UTAMA')->json('id');
    $ruang = $this->withToken($token)->postJson('/api/lokasi-pelayanan', ['kode' => 'R-101', 'nama' => 'Ruang 101', 'tipe' => 'Ruang', 'indukId' => $gedung])
        ->assertCreated()->assertJsonPath('indukNama', 'Gedung Utama')->json('id');

    $this->withToken($token)->putJson("/api/lokasi-pelayanan/{$gedung}/status", ['status' => 'Nonaktif'])
        ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $this->withToken($token)->putJson("/api/lokasi-pelayanan/{$gedung}", ['kode' => 'GD-UTAMA', 'nama' => 'Gedung Utama', 'tipe' => 'Gedung', 'indukId' => $ruang])
        ->assertUnprocessable()->assertJsonValidationErrors(['indukId']);

    $this->withToken($token)->putJson("/api/lokasi-pelayanan/{$ruang}/status", ['status' => 'Nonaktif'])->assertOk()->assertJsonPath('status', 'Nonaktif');
    $this->withToken($token)->putJson("/api/lokasi-pelayanan/{$gedung}/status", ['status' => 'Nonaktif'])->assertOk();

    expect(AuditLog::where('action', 'service_location.create')->count())->toBe(2)
        ->and(AuditLog::where('action', 'service_location.deactivate')->count())->toBe(2);
});

it('mengirim denah lengkap dengan ringkasan per tipe dan keterkaitan lokasi', function () {
    $gedung = lpLokasi(['tipe' => 'Gedung', 'name' => 'Gedung A']);
    $lantai = lpLokasi(['tipe' => 'Lantai', 'name' => 'Lantai 1', 'induk_id' => $gedung->id]);
    lpLokasi(['name' => 'Ruang 1', 'induk_id' => $lantai->id]);
    lpLokasi(['name' => 'Ruang 2', 'induk_id' => $lantai->id, 'is_active' => false]);
    $token = lpToken(UserRole::Perawat);

    $res = $this->withToken($token)->getJson('/api/lokasi-pelayanan/pohon')->assertOk();
    expect($res->json('data'))->toHaveCount(4)
        ->and($res->json('ringkasan.perTipe.Ruang'))->toBe(['total' => 2, 'aktif' => 1])
        ->and($res->json('ringkasan.total'))->toBe(4);

    $this->withToken($token)->getJson("/api/lokasi-pelayanan/{$gedung->id}/keterkaitan")->assertOk()
        ->assertJsonPath('data.jumlahTurunan', 3)
        ->assertJsonPath('data.turunan.0.nama', 'Lantai 1')
        ->assertJsonPath('data.kunjunganHariIni', 0);
});

it('mengimpor lokasi berjenjang per kode dan mengekspor induk sebelum turunannya', function () {
    $poli = Poli::create(['kode' => 'PU', 'name' => 'Poli Umum', 'jenis' => 'Poli', 'untuk_antrean' => true, 'is_active' => true]);
    $token = lpToken();

    $hasil = $this->withToken($token)->postJson('/api/lokasi-pelayanan/import', ['rows' => [
        ['baris' => 2, 'kode' => 'gd-b', 'nama' => 'Gedung B', 'tipe' => 'gedung', 'status' => ''],
        ['baris' => 3, 'kode' => 'R-B1', 'nama' => 'Ruang B1', 'tipe' => 'Ruang', 'induk_kode' => 'GD-B', 'poli_kode' => 'pu'],
        ['baris' => 4, 'kode' => 'R-B2', 'nama' => 'Ruang B2', 'tipe' => 'Ruang', 'induk_kode' => 'TIDAK-ADA'],
        ['baris' => 5, 'kode' => 'GD-B', 'nama' => '', 'deskripsi' => 'Gedung belakang'],
    ]])->assertOk()->json('data');

    expect($hasil['dibuat'])->toBe(2)->and($hasil['diubah'])->toBe(1)
        ->and($hasil['gagal'])->toHaveCount(1)->and($hasil['gagal'][0]['baris'])->toBe(4);

    $ruang = ServiceLocation::where('kode', 'R-B1')->first();
    expect($ruang->induk?->kode)->toBe('GD-B')->and($ruang->poli_id)->toBe($poli->id)
        ->and(ServiceLocation::where('kode', 'GD-B')->value('deskripsi'))->toBe('Gedung belakang')
        ->and(ServiceLocation::where('kode', 'GD-B')->value('name'))->toBe('Gedung B');

    $csv = $this->withToken($token)->get('/api/lokasi-pelayanan/ekspor')->assertOk()->streamedContent();
    $baris = array_values(array_filter(explode("\n", trim(substr($csv, 3)))));
    expect($baris[0])->toBe('kode,nama,tipe,induk_kode,poli_kode,deskripsi,status')
        ->and($baris[1])->toStartWith('GD-B,')
        ->and($baris[2])->toBe('R-B1,"Ruang B1",Ruang,GD-B,PU,,Aktif');
});
