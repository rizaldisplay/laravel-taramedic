<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\RadiologyExam;
use App\Models\RadiologyReference;
use App\Models\User;
use App\Support\Terminology\Loinc;
use App\Support\Terminology\Snomed;
use Database\Seeders\RadiologiMasterSeeder;

/**
 * Master Radiologi: referensi (DICOM/SNOMED/KFA/AE Title), katalog pemeriksaan (LOINC),
 * kesiapan SATUSEHAT, dan nonaktif tanpa hapus.
 */
function radToken(UserRole $role = UserRole::Admin): string
{
    // Singleton JWT menyimpan token request sebelumnya; reset agar pengguna benar-benar berganti.
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    $user = User::factory()->role($role)->create(['username' => 'rad_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
}

function radRef(string $jenis, string $kode): RadiologyReference
{
    return RadiologyReference::query()->where('jenis', $jenis)->where('kode', $kode)->firstOrFail();
}

function radExamPayload(array $o = []): array
{
    return [
        'kode' => 'XR-THORAX-PA',
        'nama' => 'Thorax PA Erect',
        'kategoriId' => radRef('kategori', 'RAD-KONV')->id,
        'modalitasId' => radRef('modalitas', 'DX')->id,
        'lokasiAnatomiId' => radRef('lokasi_anatomi', 'THORAX')->id,
        'proyeksiIds' => [radRef('proyeksi', 'PA')->id],
        'kontras' => 'tanpa',
        'loincCode' => '24648-8',
        'loincDisplay' => 'XR Chest PA upright',
        'icd9cmCode' => '87.44',
        ...$o,
    ];
}

beforeEach(fn () => $this->seed(RadiologiMasterSeeder::class));

it('memvalidasi check digit LOINC dan SNOMED CT', function () {
    expect(Loinc::isValid('24648-8'))->toBeTrue()
        ->and(Loinc::isValid('24648-9'))->toBeFalse()
        ->and(Loinc::isValid('XR-1'))->toBeFalse()
        ->and(Snomed::isConceptId('51185008'))->toBeTrue()
        ->and(Snomed::isConceptId('51185009'))->toBeFalse()
        ->and(Snomed::isConceptId('12345'))->toBeFalse();

    // Semua kode SNOMED di seeder harus valid.
    RadiologyReference::query()->where('jenis', 'lokasi_anatomi')->pluck('kode_standar')
        ->each(fn ($c) => expect(Snomed::isConceptId($c))->toBeTrue());
});

it('membatasi akses: tanpa login 401, farmasi 403, dokter hanya baca', function () {
    $this->getJson('/api/master-radiologi/pemeriksaan')->assertUnauthorized();
    $this->withToken(radToken(UserRole::Farmasi))->getJson('/api/master-radiologi/pemeriksaan')->assertForbidden();

    $dokter = radToken(UserRole::Dokter);
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $this->withToken($dokter)->getJson('/api/master-radiologi/opsi')->assertOk()->assertJsonCount(8, 'modalitas');
    $this->withToken($dokter)->postJson('/api/master-radiologi/pemeriksaan', radExamPayload())->assertForbidden();
    $this->withToken($dokter)->postJson('/api/master-radiologi/referensi', ['jenis' => 'kategori', 'kode' => 'X', 'nama' => 'X'])->assertForbidden();
});

it('menerapkan aturan kode standar per jenis referensi', function () {
    $t = radToken();

    $this->withToken($t)->postJson('/api/master-radiologi/referensi', ['jenis' => 'modalitas', 'kode' => 'MRI', 'nama' => 'MRI', 'kodeStandar' => 'XX'])
        ->assertUnprocessable()->assertJsonValidationErrors('kodeStandar');
    $this->withToken($t)->postJson('/api/master-radiologi/referensi', ['jenis' => 'modalitas', 'kode' => 'MRI', 'nama' => 'MRI', 'kodeStandar' => 'mr'])
        ->assertCreated()->assertJsonPath('data.kodeStandar', 'MR')->assertJsonPath('data.displayStandar', 'Magnetic Resonance');

    $this->withToken($t)->postJson('/api/master-radiologi/referensi', ['jenis' => 'lokasi_anatomi', 'kode' => 'X', 'nama' => 'X', 'kodeStandar' => '51185009', 'displayStandar' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('kodeStandar');

    $this->withToken($t)->postJson('/api/master-radiologi/referensi', ['jenis' => 'bahan_kontras', 'kode' => 'IOHEXOL', 'nama' => 'Iohexol 350'])
        ->assertUnprocessable()->assertJsonValidationErrors('rute');
    $this->withToken($t)->postJson('/api/master-radiologi/referensi', ['jenis' => 'bahan_kontras', 'kode' => 'IOHEXOL', 'nama' => 'Iohexol 350', 'rute' => 'intravena'])
        ->assertCreated()->assertJsonPath('data.rute', 'intravena')->assertJsonPath('data.kodeStandar', null);

    $this->withToken($t)->postJson('/api/master-radiologi/referensi', [
        'jenis' => 'alat', 'kode' => 'DR-01', 'nama' => 'DR Ruang 1', 'modalitasId' => radRef('modalitas', 'DX')->id, 'aeTitle' => 'dr_ruang1',
    ])->assertCreated()->assertJsonPath('data.aeTitle', 'DR_RUANG1')->assertJsonPath('data.modalitas.kode', 'DX');

    // Kode unik per jenis; jenis tidak bisa diubah.
    $this->withToken($t)->postJson('/api/master-radiologi/referensi', ['jenis' => 'proyeksi', 'kode' => 'ap', 'nama' => 'AP lagi'])
        ->assertUnprocessable()->assertJsonValidationErrors('kode');
    $ap = radRef('proyeksi', 'AP');
    $this->withToken($t)->putJson("/api/master-radiologi/referensi/{$ap->id}", ['jenis' => 'kategori', 'kode' => 'AP', 'nama' => 'AP'])
        ->assertUnprocessable()->assertJsonValidationErrors('jenis');
    $this->withToken($t)->putJson("/api/master-radiologi/referensi/{$ap->id}", ['kode' => 'AP', 'nama' => 'Antero-posterior'])
        ->assertOk()->assertJsonPath('data.nama', 'Antero-posterior');

    $this->withToken($t)->postJson('/api/master-radiologi/referensi', ['jenis' => 'parameter', 'kode' => 'EXP-KVP', 'nama' => 'Tegangan tabung'])
        ->assertUnprocessable()->assertJsonValidationErrors(['satuan', 'tipeInput']);
    $this->withToken($t)->postJson('/api/master-radiologi/referensi', ['jenis' => 'parameter', 'kode' => 'exp-kvp', 'nama' => 'Tegangan tabung', 'satuan' => 'kVp', 'tipeInput' => 'Angka'])
        ->assertCreated()->assertJsonPath('data.kode', 'EXP-KVP')->assertJsonPath('data.satuan', 'kVp')->assertJsonPath('data.tipeInput', 'Angka');

    $this->withToken($t)->getJson('/api/master-radiologi/referensi?jenis=lokasi_anatomi&q=51185008')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.kode', 'THORAX');
});

it('menyimpan pemeriksaan dengan validasi LOINC & kontras, lalu siap SATUSEHAT', function () {
    $t = radToken();

    $this->withToken($t)->postJson('/api/master-radiologi/pemeriksaan', radExamPayload(['loincCode' => '24648-9']))
        ->assertUnprocessable()->assertJsonValidationErrors('loincCode');
    $this->withToken($t)->postJson('/api/master-radiologi/pemeriksaan', radExamPayload(['kontras' => 'dengan']))
        ->assertUnprocessable()->assertJsonValidationErrors('bahanKontrasId');
    $this->withToken($t)->postJson('/api/master-radiologi/pemeriksaan', radExamPayload(['modalitasId' => radRef('kategori', 'RAD-CT')->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('modalitasId');

    $id = $this->withToken($t)->postJson('/api/master-radiologi/pemeriksaan', radExamPayload())
        ->assertCreated()
        ->assertJsonPath('data.satuSehat.status', 'siap')
        ->assertJsonPath('data.modalitas.kodeStandar', 'DX')
        ->json('data.id');

    $res = $this->withToken($t)->getJson("/api/master-radiologi/pemeriksaan/{$id}/satusehat")->assertOk()
        ->assertJsonPath('status', 'siap')
        ->assertJsonPath('kendala', [])
        ->assertJsonPath('fhir.serviceRequest.category.0.coding.0.code', '363679005')
        ->assertJsonPath('fhir.serviceRequest.code.coding.0.system', 'http://loinc.org')
        ->assertJsonPath('fhir.serviceRequest.bodySite.0.coding.0.code', '51185008')
        ->assertJsonPath('fhir.imagingStudyModality.code', 'DX')
        ->assertJsonPath('fhir.procedureCode.code', '87.44')
        ->assertJsonPath('proyeksi.0.kode', 'PA');
    expect(collect($res->json('fhir.serviceRequest.identifier'))->pluck('system')->implode(' '))->toContain('sys-ids.kemkes.go.id/acsn/');

    // Deskripsi & saklar Aktif dari form.
    $this->withToken($t)->putJson("/api/master-radiologi/pemeriksaan/{$id}", radExamPayload(['deskripsi' => 'Posisi erect, inspirasi penuh.', 'aktif' => false]))
        ->assertOk()->assertJsonPath('data.deskripsi', 'Posisi erect, inspirasi penuh.')->assertJsonPath('data.aktif', false);
    $this->withToken($t)->putJson("/api/master-radiologi/pemeriksaan/{$id}", radExamPayload(['aktif' => true]))
        ->assertOk()->assertJsonPath('data.aktif', true)->assertJsonPath('data.deskripsi', null);

    // Tanpa LOINC -> perlu dilengkapi.
    $this->withToken($t)->postJson('/api/master-radiologi/pemeriksaan', radExamPayload(['kode' => 'CT-HEAD', 'nama' => 'CT Kepala', 'loincCode' => null, 'loincDisplay' => null]))
        ->assertCreated()->assertJsonPath('data.satuSehat.status', 'perlu_dilengkapi');

    $this->withToken($t)->getJson('/api/master-radiologi/pemeriksaan?satusehat=siap')->assertJsonCount(1, 'data')->assertJsonPath('data.0.kode', 'XR-THORAX-PA');
    $this->withToken($t)->getJson('/api/master-radiologi/pemeriksaan?satusehat=perlu_dilengkapi')->assertJsonCount(1, 'data')->assertJsonPath('data.0.kode', 'CT-HEAD');
    $this->withToken($t)->getJson('/api/master-radiologi/ringkasan')
        ->assertJsonPath('pemeriksaan.total', 2)
        ->assertJsonPath('pemeriksaan.siapSatuSehat', 1)
        ->assertJsonPath('pemeriksaan.perluDilengkapi', 1)
        ->assertJsonPath('pemeriksaan.nonaktif', 0)
        ->assertJsonPath('referensi.lokasi_anatomi.total', 18)
        ->assertJsonPath('referensi.lokasi_anatomi.aktif', 18)
        ->assertJsonPath('satusehatTerkonfigurasi', false);

    expect(AuditLog::query()->where('action', 'radiologi.pemeriksaan.create')->count())->toBe(2);
});

it('menolak menonaktifkan referensi yang dipakai pemeriksaan aktif', function () {
    $t = radToken();
    $id = $this->withToken($t)->postJson('/api/master-radiologi/pemeriksaan', radExamPayload())->json('data.id');
    $pa = radRef('proyeksi', 'PA');
    $dx = radRef('modalitas', 'DX');

    $this->withToken($t)->patchJson("/api/master-radiologi/referensi/{$pa->id}/status", ['aktif' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('aktif');
    $this->withToken($t)->patchJson("/api/master-radiologi/referensi/{$dx->id}/status", ['aktif' => false])
        ->assertUnprocessable();

    $this->withToken($t)->patchJson("/api/master-radiologi/pemeriksaan/{$id}/status", ['aktif' => false])
        ->assertOk()->assertJsonPath('data.aktif', false);
    $this->withToken($t)->patchJson("/api/master-radiologi/referensi/{$pa->id}/status", ['aktif' => false])
        ->assertOk()->assertJsonPath('data.aktif', false);

    // Pemeriksaan tidak bisa diaktifkan lagi selama modalitas/kategori/lokasi/kontrasnya nonaktif.
    $this->withToken($t)->patchJson("/api/master-radiologi/referensi/{$dx->id}/status", ['aktif' => false])->assertOk();
    $this->withToken($t)->patchJson("/api/master-radiologi/pemeriksaan/{$id}/status", ['aktif' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('aktif');

    expect(RadiologyExam::query()->count())->toBe(1);
});
