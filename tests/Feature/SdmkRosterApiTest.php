<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\HealthWorker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Manajemen Klinik > SDMK > Data SDMK (roster): otorisasi, filter daftar, pendaftaran ringkas (draf),
 * ubah ringkas, data uji, hapus permanen yang aman, pemeriksaan berkas, ekspor, dan sinkron SATUSEHAT draf.
 */
function rsToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $user = User::factory()->role($role)->create(['username' => 'rs_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function rsReferensi(): array
{
    $ts = ['created_at' => now(), 'updated_at' => now()];
    DB::table('sdmk_references')->insert([
        ['type' => 'jenis_sdmk', 'value' => 'tenaga_keperawatan', 'label' => 'Tenaga Keperawatan', 'parent_value' => null, ...$ts],
        ['type' => 'profesi', 'value' => 'perawat', 'label' => 'Perawat', 'parent_value' => 'tenaga_keperawatan', ...$ts],
        ['type' => 'profesi', 'value' => 'bidan', 'label' => 'Bidan', 'parent_value' => 'tenaga_keperawatan', ...$ts],
        ['type' => 'kompetensi_utama', 'value' => 'asuhan_keperawatan', 'label' => 'Asuhan Keperawatan', 'parent_value' => null, ...$ts],
    ]);
    $facility = DB::table('facilities')->insertGetId(['name' => 'Klinik Utama', 'is_active' => true, ...$ts]);
    $poli = DB::table('polis')->insertGetId(['name' => 'Poli Umum', 'kode' => 'PU', 'is_active' => true, 'facility_id' => $facility, ...$ts]);
    $poli2 = DB::table('polis')->insertGetId(['name' => 'Poli Gigi', 'kode' => 'PG', 'is_active' => true, 'facility_id' => $facility, ...$ts]);

    return ['facility' => $facility, 'poli' => $poli, 'poli2' => $poli2];
}

/** SDMK dengan identitas lengkap. */
function rsWorker(array $o = []): int
{
    static $n = 0;
    $n++;
    $ts = ['created_at' => now(), 'updated_at' => now()];

    return DB::table('health_workers')->insertGetId([
        'sdmk_code' => sprintf('SDMK-9%05d', $n), 'nik' => sprintf('32010101019%05d', $n), 'nama_lengkap' => "Pegawai {$n}",
        'tanggal_lahir' => '1985-01-01', 'jenis_kelamin' => 'Perempuan', 'nomor_hp' => '081299990001',
        'alamat_lengkap' => 'Jl. Contoh', 'province_code' => '32', 'regency_code' => '32.01',
        'district_code' => '32.01.01', 'village_code' => '32.01.01.2001', 'province_name' => 'Jawa Barat',
        'regency_name' => 'Kab. Bogor', 'district_name' => 'Cibinong', 'village_name' => 'Pakansari',
        'nama_kontak_darurat' => 'Kontak', 'hubungan_kontak_darurat' => 'Saudara', 'nomor_hp_kontak_darurat' => '081299990002',
        'jenis_sdmk' => 'tenaga_keperawatan', 'profesi' => 'perawat', 'status' => 'Aktif', 'license_status' => 'Aktif', ...$ts, ...$o,
    ]);
}

it('membatasi roster: baca semua akun aktif, ubah pengelola, hapus permanen Superadmin', function () {
    $this->getJson('/api/sdmk')->assertUnauthorized();
    $id = rsWorker();

    $token = rsToken(UserRole::Perawat);
    $this->withToken($token)->getJson('/api/sdmk')->assertOk()
        ->assertJsonPath('bisaKelola', false)
        ->assertJsonPath('data.0.nikSamar', '3201********0001')
        ->assertJsonMissingPath('data.0.nik');
    $this->withToken($token)->getJson("/api/sdmk/{$id}")->assertForbidden();
    $this->withToken($token)->postJson('/api/sdmk/ringkas', [])->assertForbidden();
    $this->withToken($token)->patchJson("/api/sdmk/{$id}/ringkas", [])->assertForbidden();
    $this->withToken($token)->putJson("/api/sdmk/{$id}/catatan", ['catatan' => 'x'])->assertForbidden();
    $this->withToken($token)->getJson('/api/sdmk/ekspor')->assertForbidden();
    $this->withToken($token)->getJson('/api/sdmk/data-uji/kandidat')->assertForbidden();
    $this->withToken($token)->deleteJson('/api/sdmk/tidak-aktif', ['ids' => [$id]])->assertForbidden();
});

it('Admin Sistem boleh mengelola tetapi tidak boleh hapus permanen', function () {
    $id = rsWorker(['status' => 'Tidak Aktif']);
    $token = rsToken(UserRole::AdminSistem);

    $this->withToken($token)->getJson('/api/sdmk')->assertOk()
        ->assertJsonPath('bisaKelola', true)->assertJsonPath('bisaHapusPermanen', false);
    $this->withToken($token)->deleteJson('/api/sdmk/tidak-aktif', ['ids' => [$id]])->assertForbidden();
    expect(HealthWorker::withTrashed()->find($id))->not->toBeNull();
});

it('memfilter daftar per profesi, unit, status SIP, dan menghitung statistik jenis kelamin', function () {
    $r = rsReferensi();
    $valid = rsWorker(['nama_lengkap' => 'Ani Valid', 'jenis_kelamin' => 'Perempuan']);
    $kedaluwarsa = rsWorker(['nama_lengkap' => 'Budi Lewat', 'jenis_kelamin' => 'Laki-laki', 'str_expires_at' => now()->subDay()->toDateString()]);
    $bidan = rsWorker(['nama_lengkap' => 'Citra Bidan', 'profesi' => 'bidan', 'license_status' => 'Tidak Aktif']);
    DB::table('worker_placements')->insert([
        'health_worker_id' => $valid, 'facility_id' => $r['facility'], 'poli_id' => $r['poli'], 'peran' => 'pelaksana',
        'status' => 'Aktif', 'tanggal_mulai' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $token = rsToken();

    $this->withToken($token)->getJson('/api/sdmk?profesi=bidan')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $bidan)
        ->assertJsonPath('data.0.profesiLabel', 'Bidan')->assertJsonPath('data.0.statusSip', 'Menunggu verifikasi');
    $this->withToken($token)->getJson("/api/sdmk?poliId={$r['poli']}")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.unitPoli', 'Poli Umum')->assertJsonPath('data.0.tempatPraktikUtama', 'Klinik Utama');
    $this->withToken($token)->getJson('/api/sdmk?statusSip=Kedaluwarsa')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $kedaluwarsa);
    $this->withToken($token)->getJson('/api/sdmk?statusSip=Valid')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $valid);
    $this->withToken($token)->getJson('/api/sdmk?statusSip=Lainnya')->assertUnprocessable();

    $this->withToken($token)->getJson('/api/sdmk/stats')->assertOk()
        ->assertJsonPath('total', 3)->assertJsonPath('lakiLaki', 1)->assertJsonPath('perempuan', 2)
        ->assertJsonPath('izinKadaluwarsa', 1)->assertJsonPath('dataBelumLengkap', 0);
});

it('mendaftarkan SDMK ringkas sebagai draf, menolak duplikat NIK, dan menolak sinkron SATUSEHAT', function () {
    $r = rsReferensi();
    $token = rsToken();

    $this->withToken($token)->postJson('/api/sdmk/ringkas', ['nama' => 'Ns. Rina', 'nik' => '123', 'jenisKelamin' => 'X', 'profesi' => 'Pilot'])
        ->assertUnprocessable()->assertJsonValidationErrors(['nik', 'jenisKelamin', 'profesi']);

    $res = $this->withToken($token)->postJson('/api/sdmk/ringkas', [
        'nama' => 'Ns. Rina Kartika, S.Kep', 'nik' => '3201010101990077', 'jenisKelamin' => 'Perempuan',
        'profesi' => 'perawat', 'kompetensi' => 'asuhan keperawatan', 'unit' => 'poli umum', 'nomorStr' => 'STR-001',
    ])->assertCreated()
        ->assertJsonPath('namaLengkap', 'Ns. Rina Kartika, S.Kep')
        ->assertJsonPath('jenisSdmk', 'tenaga_keperawatan')
        ->assertJsonPath('kompetensi', 'asuhan_keperawatan')
        ->assertJsonPath('unitPoli', 'Poli Umum')
        ->assertJsonPath('identitasLengkap', false)
        ->assertJsonPath('statusSip', 'Menunggu verifikasi');
    $id = $res->json('id');

    $w = HealthWorker::find($id);
    expect($w->gelar_depan)->toBe('Ns.')->and($w->nama_lengkap)->toBe('Rina Kartika')->and($w->gelar_belakang)->toBe('S.Kep');
    expect(DB::table('worker_placements')->where('health_worker_id', $id)->where('poli_id', $r['poli'])->where('peran', 'pelaksana')->exists())->toBeTrue();
    expect(AuditLog::where('action', 'sdmk.create')->count())->toBe(1);

    $this->withToken($token)->postJson('/api/sdmk/ringkas', [
        'nama' => 'Orang Lain', 'nik' => '3201010101990077', 'jenisKelamin' => 'Laki-laki', 'profesi' => 'Perawat',
    ])->assertUnprocessable()->assertJsonValidationErrors(['nik']);

    $this->withToken($token)->getJson('/api/sdmk?kelengkapan=draf')->assertOk()->assertJsonCount(1, 'data');
    $this->withToken($token)->postJson("/api/sdmk/{$id}/integrasi/verify")
        ->assertUnprocessable()->assertJsonPath('error_code', 'identitas_belum_lengkap');
});

it('mengubah nama, profesi, unit, dan status dari roster', function () {
    $r = rsReferensi();
    $id = rsWorker();
    DB::table('worker_placements')->insert([
        'health_worker_id' => $id, 'facility_id' => $r['facility'], 'poli_id' => $r['poli'], 'peran' => 'pelaksana',
        'status' => 'Aktif', 'tanggal_mulai' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $token = rsToken();

    $this->withToken($token)->patchJson("/api/sdmk/{$id}/ringkas", ['nama' => 'Bdn. Sari', 'profesi' => 'Bidan', 'nik' => '3201010101990099', 'status' => 'Aktif'])
        ->assertUnprocessable()->assertJsonValidationErrors(['nik']);

    $this->withToken($token)->patchJson("/api/sdmk/{$id}/ringkas", ['nama' => 'Bdn. Sari Lestari', 'profesi' => 'Bidan', 'unit' => 'PG', 'status' => 'Cuti'])
        ->assertOk()->assertJsonPath('profesi', 'bidan')->assertJsonPath('unitPoli', 'Poli Gigi')->assertJsonPath('status', 'Cuti');

    expect(DB::table('worker_placements')->where('health_worker_id', $id)->count())->toBe(1);
    expect(AuditLog::where('action', 'sdmk.update')->count())->toBe(1);
});

it('memindai, menandai, dan menghapus penanda data uji', function () {
    $nik = rsWorker(['nik' => '9999010101990001', 'nama_lengkap' => 'Andi']);
    $nama = rsWorker(['nama_lengkap' => 'Pegawai Uji Coba']);
    rsWorker(['nama_lengkap' => 'Fujiati Rahayu']);   // "uji" di dalam kata: bukan kandidat
    $token = rsToken(UserRole::AdminSistem);

    $kandidat = $this->withToken($token)->getJson('/api/sdmk/data-uji/kandidat')->assertOk()->json('data');
    expect(collect($kandidat)->pluck('id')->sort()->values()->all())->toBe(collect([$nik, $nama])->sort()->values()->all());
    expect(json_encode($kandidat))->not->toContain('9999010101990001');

    $this->withToken($token)->putJson('/api/sdmk/data-uji', ['ids' => [$nik, $nama]])->assertUnprocessable();
    $this->withToken($token)->putJson('/api/sdmk/data-uji', ['ids' => [$nik, $nama], 'tandai' => true])->assertOk()->assertJsonPath('diubah', 2);
    $this->withToken($token)->getJson('/api/sdmk?dataUji=1')->assertOk()->assertJsonCount(2, 'data');
    $this->withToken($token)->getJson('/api/sdmk/data-uji/kandidat')->assertOk()->assertJsonCount(0, 'data');
    $this->withToken($token)->putJson('/api/sdmk/data-uji', ['ids' => [$nik], 'tandai' => false])->assertOk()->assertJsonPath('diubah', 1);
    expect(AuditLog::where('action', 'like', 'sdmk.test_data.%')->count())->toBe(2);
});

it('hanya menghapus permanen SDMK tidak aktif yang aman dan melaporkan sisanya', function () {
    Storage::fake('local');
    config(['sdmk.disk' => 'local']);
    $r = rsReferensi();
    Storage::disk('local')->put('sdmk/foto/a.jpg', 'x');
    $aman = rsWorker(['status' => 'Tidak Aktif', 'foto_path' => 'sdmk/foto/a.jpg']);
    $aktif = rsWorker();
    $dokter = rsWorker(['status' => 'Tidak Aktif']);
    DB::table('doctors')->insert(['name' => 'dr. X', 'poli_id' => $r['poli'], 'health_worker_id' => $dokter, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
    $ditempatkan = rsWorker(['status' => 'Tidak Aktif']);
    DB::table('worker_placements')->insert([
        'health_worker_id' => $ditempatkan, 'facility_id' => $r['facility'], 'poli_id' => $r['poli'], 'peran' => 'pelaksana',
        'status' => 'Nonaktif', 'tanggal_mulai' => '2025-01-01', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $token = rsToken();

    $res = $this->withToken($token)->deleteJson('/api/sdmk/tidak-aktif', ['ids' => [$aman, $aktif, $dokter, $ditempatkan]])
        ->assertOk()->assertJsonPath('dihapus', 1)->assertJsonCount(3, 'dilewati');

    expect(HealthWorker::withTrashed()->find($aman))->toBeNull();
    expect(HealthWorker::whereIn('id', [$aktif, $dokter, $ditempatkan])->count())->toBe(3);
    expect(collect($res->json('dilewati'))->pluck('alasan')->all())->toContain('Terhubung dengan Master Dokter', 'Masih punya riwayat penempatan unit');
    Storage::disk('local')->assertMissing('sdmk/foto/a.jpg');
    expect(AuditLog::where('action', 'sdmk.force_delete')->count())->toBe(1);
});

it('melaporkan berkas SDMK yang hilang dari disk', function () {
    Storage::fake('local');
    config(['sdmk.disk' => 'local']);
    Storage::disk('local')->put('sdmk/foto/ada.jpg', 'x');
    $ada = rsWorker(['foto_path' => 'sdmk/foto/ada.jpg']);
    $hilang = rsWorker(['foto_path' => 'sdmk/foto/hilang.jpg']);
    $token = rsToken();

    $this->withToken($token)->postJson('/api/sdmk/berkas/periksa', ['ids' => []])->assertUnprocessable();
    $this->withToken($token)->postJson('/api/sdmk/berkas/periksa', ['ids' => [$ada, $hilang]])->assertOk()
        ->assertJsonPath('diperiksa', 2)->assertJsonCount(1, 'hilang')
        ->assertJsonPath('hilang.0.id', $hilang)->assertJsonPath('hilang.0.berkas.0', 'Foto');
});

it('mengekspor roster CSV berisi NIK dengan pelindung rumus dan mencatat audit', function () {
    rsWorker(['nama_lengkap' => '=HYPERLINK("x")']);
    $token = rsToken();

    $csv = $this->withToken($token)->get('/api/sdmk/ekspor')->assertOk()->streamedContent();

    expect($csv)->toContain('kode_sdmk,nik,nama_lengkap')
        ->and($csv)->toContain('3201010101900')
        ->and($csv)->toContain("'=HYPERLINK");
    expect(AuditLog::where('action', 'sdmk.export')->count())->toBe(1);
});

it('menyimpan penempatan dari formulir lengkap dengan atau tanpa ruangan (regresi kolom room_id)', function () {
    $r = rsReferensi();
    DB::table('sdmk_references')->insert(['type' => 'peran_unit', 'value' => 'pelaksana', 'label' => 'Pelaksana', 'created_at' => now(), 'updated_at' => now()]);
    $ruang = DB::table('service_locations')->insertGetId([
        'kode' => 'R-01', 'name' => 'Ruang Periksa 1', 'tipe' => 'Ruang', 'poli_id' => $r['poli'], 'facility_id' => $r['facility'],
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $id = rsWorker();
    $token = rsToken();
    $data = ['fasyankes' => (string) $r['facility'], 'poli' => (string) $r['poli'], 'peran' => 'pelaksana', 'status' => 'Aktif',
        'tanggalMulai' => '2026-12-01', 'penanggungJawabUnit' => false];

    $this->withToken($token)->postJson("/api/sdmk/{$id}/penempatan", $data)->assertCreated();
    $this->withToken($token)->postJson("/api/sdmk/{$id}/penempatan", [...$data, 'ruangan' => (string) $ruang])->assertCreated();

    expect(DB::table('worker_placements')->where('health_worker_id', $id)->pluck('service_location_id')->sort()->values()->all())
        ->toBe([null, $ruang]);
});

it('mempertahankan jabatan nonaktif pada penempatan lama tetapi menolaknya untuk penempatan baru', function () {
    $r = rsReferensi();
    DB::table('sdmk_references')->insert([
        ['type' => 'peran_unit', 'value' => 'pelaksana', 'label' => 'Pelaksana', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ['type' => 'jabatan', 'value' => 'staf', 'label' => 'Staf', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $id = rsWorker();
    $token = rsToken();
    $data = ['fasyankes' => (string) $r['facility'], 'poli' => (string) $r['poli'], 'peran' => 'pelaksana', 'jabatan' => 'staf',
        'status' => 'Aktif', 'tanggalMulai' => '2026-12-01', 'penanggungJawabUnit' => false];

    $this->withToken($token)->postJson("/api/sdmk/{$id}/penempatan", $data)->assertCreated();
    $penempatan = DB::table('worker_placements')->where('health_worker_id', $id)->value('id');
    DB::table('sdmk_references')->where('value', 'staf')->update(['is_active' => false]);

    $this->withToken($token)->putJson("/api/sdmk/{$id}/penempatan/{$penempatan}", [...$data, 'catatan' => 'diubah'])->assertOk();
    $this->withToken($token)->postJson("/api/sdmk/{$id}/penempatan", $data)->assertUnprocessable()->assertJsonValidationErrors(['jabatan']);
});
