<?php

use App\Enums\Tindakan\KategoriTindakan;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Poli;
use App\Models\Procedure;
use App\Models\ProcedureTariff;
use App\Models\User;
use App\Support\Terminology\Icd9cm;
use App\Support\Terminology\Snomed;
use Database\Seeders\SdmkMasterSeeder;
use Illuminate\Support\Carbon;

/**
 * Master Tindakan: SATUSEHAT Procedure (ICD-9-CM + SNOMED CT, category SNOMED), tarif dengan
 * masa berlaku, riwayat, impor/ekspor, dan nonaktif tanpa hapus.
 */
function tndToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    $user = User::factory()->role($role)->create(['username' => 'tnd_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');

    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function tndPayload(array $o = []): array
{
    return [
        'nama' => 'Pemeriksaan fisik umum',
        'kategori' => 'pemeriksaan',
        'icd9cmCode' => '897',
        'icd9cmDisplay' => 'General physical examination',
        'kptlCode' => 'KPTL.01.01.008',
        'profesi' => ['dokter_umum'],
        'tarifUmum' => 60000,
        ...$o,
    ];
}

beforeEach(fn () => $this->seed(SdmkMasterSeeder::class));

it('memakai kode SNOMED kategori yang valid dan menormalkan ICD-9-CM', function () {
    foreach (KategoriTindakan::cases() as $k) {
        expect(Snomed::isConceptId($k->snomed()[0]))->toBeTrue($k->value);
    }
    expect(Icd9cm::normalize('8944'))->toBe('89.44')
        ->and(Icd9cm::normalize('897'))->toBe('89.7')
        ->and(Icd9cm::isValid('87.44'))->toBeTrue()
        ->and(Icd9cm::isValid('A1.0'))->toBeFalse();
});

it('wajib login dan hanya admin yang boleh mengubah', function () {
    $this->getJson('/api/master-tindakan')->assertUnauthorized();

    $dokter = tndToken(UserRole::Dokter);
    $this->withToken($dokter)->getJson('/api/master-tindakan')->assertOk();
    $this->withToken($dokter)->postJson('/api/master-tindakan', tndPayload())->assertForbidden();
    $this->withToken(tndToken(UserRole::Farmasi))->getJson('/api/master-tindakan')->assertForbidden();
});

it('menambah tindakan dengan kode otomatis, kesiapan SATUSEHAT, tarif, dan riwayat', function () {
    $token = tndToken();

    $this->withToken($token)->getJson('/api/master-tindakan/opsi')
        ->assertOk()->assertJsonPath('kodeBerikutnya', 'TND-0001')
        ->assertJsonFragment(['value' => 'pemeriksaan', 'snomed' => '103693007']);

    $res = $this->withToken($token)->postJson('/api/master-tindakan', tndPayload())->assertCreated();
    $res->assertJsonPath('data.kode', 'TND-0001')
        ->assertJsonPath('data.icd9cm.code', '89.7')
        ->assertJsonPath('data.mappingStatus', 'perlu_review')
        ->assertJsonPath('data.tarifUmum', 60000)
        ->assertJsonPath('data.tarifBpjs', null)
        ->assertJsonPath('data.unit', null)
        ->assertJsonPath('data.profesi.0.label', 'Dokter Umum')
        ->assertJsonPath('data.satuSehat.status', 'siap')
        ->assertJsonPath('data.satuSehat.category.code', '103693007')
        ->assertJsonPath('data.satuSehat.coding.0.system', 'http://hl7.org/fhir/sid/icd-9-cm');
    $id = $res->json('data.id');

    $this->withToken($token)->getJson("/api/master-tindakan/$id/satusehat")
        ->assertOk()->assertJsonPath('fhir.resourceType', 'Procedure')
        ->assertJsonPath('fhir.code.coding.0.code', '89.7');

    // Tanpa ICD-9-CM -> belum siap.
    $this->withToken($token)->postJson('/api/master-tindakan', tndPayload(['nama' => 'Edukasi', 'kategori' => 'edukasi', 'icd9cmCode' => null, 'icd9cmDisplay' => null]))
        ->assertCreated()->assertJsonPath('data.kode', 'TND-0002')
        ->assertJsonPath('data.mappingStatus', 'belum_dipetakan')
        ->assertJsonPath('data.satuSehat.status', 'perlu_dilengkapi');

    $this->withToken($token)->postJson('/api/master-tindakan', tndPayload(['snomedCode' => '5880006']))
        ->assertUnprocessable()->assertJsonValidationErrors('snomedCode');
    $this->withToken($token)->postJson('/api/master-tindakan', tndPayload(['kode' => 'TND-0001']))
        ->assertUnprocessable()->assertJsonValidationErrors('kode');
    $this->withToken($token)->postJson('/api/master-tindakan', tndPayload(['profesi' => ['tukang']]))
        ->assertUnprocessable();

    expect(AuditLog::query()->where('action', 'tindakan.create')->count())->toBe(2);
});

it('menyimpan riwayat tarif dan mereset validasi saat kode berubah', function () {
    $token = tndToken();
    $id = $this->withToken($token)->postJson('/api/master-tindakan', tndPayload(['mappingStatus' => 'tervalidasi_lokal']))->json('data.id');

    // Hari berikutnya: tarif lama ditutup, tarif baru dibuat.
    Carbon::setTestNow(now()->addDay());
    $this->withToken($token)->putJson("/api/master-tindakan/$id", tndPayload(['tarifUmum' => 75000, 'tarifBpjs' => 50000, 'icd9cmCode' => '89.03', 'kode' => 'X']))
        ->assertUnprocessable()->assertJsonValidationErrors('kode');
    $res = $this->withToken($token)->putJson("/api/master-tindakan/$id", tndPayload(['tarifUmum' => 75000, 'tarifBpjs' => 50000, 'icd9cmCode' => '89.03']))
        ->assertOk();
    $res->assertJsonPath('data.tarifUmum', 75000)->assertJsonPath('data.tarifBpjs', 50000)
        ->assertJsonPath('data.mappingStatus', 'perlu_review');

    $umum = ProcedureTariff::query()->where('procedure_id', $id)->where('penjamin', 'umum')->orderBy('id')->get();
    expect($umum)->toHaveCount(2)
        ->and($umum[0]->berlaku_sampai)->not->toBeNull()
        ->and($umum[1]->berlaku_sampai)->toBeNull();

    $riwayat = $this->withToken($token)->getJson("/api/master-tindakan/$id/riwayat")->assertOk();
    expect(collect($riwayat->json('riwayat'))->pluck('aktivitas')->implode(' | '))
        ->toContain('Tarif Umum diubah dari Rp 60.000 menjadi Rp 75.000')
        ->toContain('ICD-9-CM');
    expect($riwayat->json('tarif'))->toHaveCount(3);
    Carbon::setTestNow();
});

it('menonaktifkan tanpa hapus, memfilter, dan mengurutkan berdasar tarif', function () {
    $token = tndToken();
    $poli = Poli::query()->firstOrCreate(['name' => 'Poli Anak']);
    $poli->update(['kode' => 'POLI-ANAK']);
    $a = $this->withToken($token)->postJson('/api/master-tindakan', tndPayload(['nama' => 'Konsultasi anak', 'kategori' => 'konsultasi', 'poliId' => $poli->id, 'tarifUmum' => 140000]))->json('data.id');
    $this->withToken($token)->postJson('/api/master-tindakan', tndPayload(['tarifUmum' => 25000]));

    $this->withToken($token)->getJson("/api/master-tindakan?scope={$poli->id}")
        ->assertJsonPath('meta.totalData', 1)->assertJsonPath('data.0.unit.kode', 'POLI-ANAK');
    $this->withToken($token)->getJson('/api/master-tindakan?scope=semua')->assertJsonPath('meta.totalData', 1);
    $this->withToken($token)->getJson('/api/master-tindakan?urut=tarifUmum&arah=desc')
        ->assertJsonPath('data.0.id', $a);
    $this->withToken($token)->getJson('/api/master-tindakan?q=89.7')->assertJsonPath('meta.totalData', 2);

    $this->withToken($token)->patchJson("/api/master-tindakan/$a/status", ['aktif' => false])
        ->assertOk()->assertJsonPath('data.status', 'nonaktif')->assertJsonPath('data.satuSehat.status', 'perlu_dilengkapi');
    $this->withToken($token)->getJson('/api/master-tindakan?status=aktif')->assertJsonPath('meta.totalData', 1);
    $this->withToken($token)->deleteJson("/api/master-tindakan/$a")->assertStatus(405);
    expect(Procedure::query()->count())->toBe(2);
});

it('mengimpor CSV per baris dan mengekspor dengan kolom template', function () {
    $token = tndToken();
    Poli::query()->firstOrCreate(['name' => 'Poli Umum'])->update(['kode' => 'POLI-UMUM']);

    $res = $this->withToken($token)->postJson('/api/master-tindakan/import', ['rows' => [
        ['baris' => 2, 'kode' => 'TND-0101', 'nama' => 'Nebulisasi', 'kategori' => 'Tindakan Medis', 'unitScope' => 'Poli Umum', 'icd9cm' => '93.94', 'icd9cmDisplay' => 'Respiratory medication administered by nebulizer', 'tarifUmum' => 'Rp 75.000', 'profesi' => 'Perawat;dokter_umum'],
        ['baris' => 3, 'kode' => '', 'nama' => 'Edukasi gizi', 'kategori' => 'edukasi'],
        ['baris' => 4, 'kode' => 'TND-0102', 'nama' => 'Salah', 'kategori' => 'Bedah jantung'],
        ['baris' => 5, 'kode' => 'TND-0103', 'nama' => 'X', 'icd9cm' => 'AB'],
        ['baris' => 6, 'kode' => 'TND-0104', 'nama' => 'Y', 'unitScope' => 'Poli Gigi'],
    ]])->assertOk();

    $res->assertJsonPath('data.dibuat', 2)->assertJsonCount(3, 'data.gagal')
        ->assertJsonPath('data.gagal.0.baris', 4);

    $neb = Procedure::query()->where('kode', 'TND-0101')->first();
    expect($neb->profesi)->toBe(['perawat', 'dokter_umum'])
        ->and($neb->poli->kode)->toBe('POLI-UMUM')
        ->and((float) $neb->tarifAktif->first()->nominal)->toBe(75000.0);

    // Ulang impor tanpa perubahan -> tidak berubah; ubah tarif -> diperbarui (kategori lama tetap).
    $this->withToken($token)->postJson('/api/master-tindakan/import', ['rows' => [
        ['kode' => 'TND-0101', 'nama' => 'Nebulisasi'],
        ['kode' => 'TND-0101', 'tarifUmum' => '80000'],
    ]])->assertJsonPath('data.tidakBerubah', 1)->assertJsonPath('data.diperbarui', 1);
    expect($neb->fresh()->kategori)->toBe(KategoriTindakan::TindakanMedis);

    $csv = $this->withToken($token)->get('/api/master-tindakan/ekspor')->assertOk()->streamedContent();
    expect($csv)->toContain('kode,nama_tindakan,kategori,unit_scope')
        ->and($csv)->toContain('TND-0101,Nebulisasi,"Tindakan Medis",POLI-UMUM');

    $this->withToken(tndToken(UserRole::Perawat))->postJson('/api/master-tindakan/import', ['rows' => [['kode' => 'A']]])->assertForbidden();
});
