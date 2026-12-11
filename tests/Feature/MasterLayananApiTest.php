<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ClinicService;
use App\Models\ClinicServiceTariff;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Master Layanan: layanan operasional klinik dengan tarif internal (umum/BPJS/asuransi) bermasa
 * berlaku, riwayat, impor/ekspor CSV, dan nonaktif tanpa hapus.
 */
function lynToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    $user = User::factory()->role($role)->create(['username' => 'lyn_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');

    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function lynPayload(array $o = []): array
{
    return ['kode' => 'rj umum', 'nama' => 'Rawat Jalan Umum', 'deskripsi' => 'Kunjungan poli umum.', 'tarifUmum' => 50000, ...$o];
}

it('wajib login, semua staf boleh membaca, hanya admin yang mengubah', function () {
    $this->getJson('/api/master-layanan')->assertUnauthorized();

    $farmasi = lynToken(UserRole::Farmasi);
    $this->withToken($farmasi)->getJson('/api/master-layanan')->assertOk();
    $this->withToken($farmasi)->postJson('/api/master-layanan', lynPayload())->assertForbidden();
    $this->withToken($farmasi)->postJson('/api/master-layanan/import', ['rows' => [['kode' => 'X']]])->assertForbidden();
});

it('menambah layanan, menormalkan kode, menolak kode ganda dan tarif umum kosong', function () {
    $token = lynToken();

    $this->withToken($token)->postJson('/api/master-layanan', lynPayload(['tarifBpjs' => 0]))->assertCreated()
        ->assertJsonPath('data.kode', 'RJ-UMUM')
        ->assertJsonPath('data.tarifUmum', 50000)
        ->assertJsonPath('data.tarifBpjs', 0)
        ->assertJsonPath('data.tarifAsuransi', null)
        ->assertJsonPath('data.status', 'aktif');

    $this->withToken($token)->postJson('/api/master-layanan', lynPayload())->assertUnprocessable()->assertJsonValidationErrors('kode');
    $this->withToken($token)->postJson('/api/master-layanan', lynPayload(['kode' => 'LAIN', 'tarifUmum' => null]))
        ->assertUnprocessable()->assertJsonValidationErrors('tarifUmum');
    $this->withToken($token)->postJson('/api/master-layanan', lynPayload(['kode' => 'A/B']))
        ->assertUnprocessable()->assertJsonValidationErrors('kode');

    expect(AuditLog::query()->where('action', 'layanan.create')->count())->toBe(1);
});

it('mengubah tarif dengan riwayat masa berlaku dan tidak mengubah kode', function () {
    Carbon::setTestNow('2026-12-01 09:00:00');
    $token = lynToken();
    $id = $this->withToken($token)->postJson('/api/master-layanan', lynPayload())->json('data.id');

    $this->withToken($token)->putJson("/api/master-layanan/{$id}", ['kode' => 'BARU', 'nama' => 'X', 'tarifUmum' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('kode');

    Carbon::setTestNow('2026-12-05 09:00:00');
    $this->withToken($token)->putJson("/api/master-layanan/{$id}", ['nama' => 'Rawat Jalan Umum', 'tarifUmum' => 60000, 'tarifAsuransi' => 75000])
        ->assertOk()->assertJsonPath('data.tarifUmum', 60000)->assertJsonPath('data.tarifAsuransi', 75000);

    $lama = ClinicServiceTariff::query()->where('clinic_service_id', $id)->where('penjamin', 'umum')->oldest('id')->first();
    expect($lama->berlaku_sampai->toDateString())->toBe('2026-12-04')
        ->and(ClinicServiceTariff::query()->where('clinic_service_id', $id)->whereNull('berlaku_sampai')->count())->toBe(2);

    $r = $this->withToken($token)->getJson("/api/master-layanan/{$id}/riwayat")->assertOk();
    expect(collect($r->json('riwayat'))->pluck('aktivitas')->implode(' '))
        ->toContain('Tarif Umum diubah dari Rp 50.000 menjadi Rp 60.000')
        ->toContain('Tarif Asuransi diubah dari belum diatur menjadi Rp 75.000');
    expect($r->json('tarif'))->toHaveCount(3);

    // Simpan tanpa perubahan tidak menambah riwayat.
    $jumlah = count($r->json('riwayat'));
    $this->withToken($token)->putJson("/api/master-layanan/{$id}", ['nama' => 'Rawat Jalan Umum', 'tarifUmum' => 60000])->assertOk();
    expect($this->withToken($token)->getJson("/api/master-layanan/{$id}/riwayat")->json('riwayat'))->toHaveCount($jumlah);

    Carbon::setTestNow();
});

it('mencari, memfilter, mengurutkan, dan menonaktifkan tanpa hapus', function () {
    $token = lynToken();
    foreach ([['KONSULTASI', 'Konsultasi Dokter', 40000], ['VAKSINASI', 'Vaksinasi', 90000], ['DISPENSING', 'Dispensing Obat', 10000]] as [$k, $n, $t]) {
        $this->withToken($token)->postJson('/api/master-layanan', ['kode' => $k, 'nama' => $n, 'tarifUmum' => $t])->assertCreated();
    }
    $id = ClinicService::query()->where('kode', 'VAKSINASI')->value('id');

    $this->withToken($token)->patchJson("/api/master-layanan/{$id}/status", ['aktif' => false])->assertOk()->assertJsonPath('data.status', 'nonaktif');
    $this->withToken($token)->deleteJson("/api/master-layanan/{$id}")->assertStatus(405);

    $this->withToken($token)->getJson('/api/master-layanan?q=dok')->assertOk()->assertJsonPath('meta.totalData', 1)->assertJsonPath('data.0.kode', 'KONSULTASI');
    $this->withToken($token)->getJson('/api/master-layanan?q=50%25')->assertOk()->assertJsonPath('meta.totalData', 0);
    $this->withToken($token)->getJson('/api/master-layanan?status=nonaktif')->assertJsonPath('meta.totalData', 1);
    $this->withToken($token)->getJson('/api/master-layanan')->assertJsonPath('ringkasan.total', 3)->assertJsonPath('ringkasan.aktif', 2);
    expect($this->withToken($token)->getJson('/api/master-layanan?urut=tarifUmum&arah=desc')->json('data.*.kode'))
        ->toBe(['VAKSINASI', 'KONSULTASI', 'DISPENSING']);
});

it('mengimpor CSV per baris dan mengekspor dengan pengaman formula', function () {
    $token = lynToken();
    $this->withToken($token)->postJson('/api/master-layanan', lynPayload(['kode' => 'KONSULTASI', 'tarifBpjs' => 30000]))->assertCreated();

    $res = $this->withToken($token)->postJson('/api/master-layanan/import', ['rows' => [
        ['baris' => 2, 'kode' => 'konsultasi', 'nama' => '', 'tarifUmum' => '45.000', 'tarifBpjs' => ''],
        ['baris' => 3, 'kode' => 'VAKSINASI', 'nama' => '=Vaksin', 'tarifUmum' => '90000', 'status' => 'aktif'],
        ['baris' => 4, 'kode' => 'BARU', 'nama' => 'Tanpa tarif'],
        ['baris' => 5, 'kode' => 'X', 'nama' => 'Status salah', 'tarifUmum' => '1', 'status' => 'mungkin'],
        ['baris' => 6, 'kode' => 'KONSULTASI', 'tarifUmum' => '45000'],
    ]])->assertOk();
    $res->assertJsonPath('data.dibuat', 1)->assertJsonPath('data.diperbarui', 1)->assertJsonPath('data.tidakBerubah', 1)
        ->assertJsonPath('data.gagal.0.baris', 4)->assertJsonPath('data.gagal.1.baris', 5);

    $k = $this->withToken($token)->getJson('/api/master-layanan?q=konsultasi')->json('data.0');
    expect($k['nama'])->toBe('Rawat Jalan Umum')->and($k['tarifUmum'])->toEqual(45000)->and($k['tarifBpjs'])->toEqual(30000);

    $csv = $this->withToken($token)->get('/api/master-layanan/ekspor')->assertOk()->streamedContent();
    expect($csv)->toStartWith("\xEF\xBB\xBFkode,nama_layanan,deskripsi,tarif_umum,tarif_bpjs_internal,tarif_asuransi_internal,status")
        ->toContain("VAKSINASI,'=Vaksin,,90000,,,aktif")
        ->toContain('KONSULTASI,"Rawat Jalan Umum","Kunjungan poli umum.",45000,30000,,aktif');
});
