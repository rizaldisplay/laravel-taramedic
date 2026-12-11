<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Icd10Code;
use App\Models\User;
use App\Support\Terminology\Icd10;

/**
 * Master Diagnosis ICD-10: CRUD tanpa hapus, impor batch, validasi mapping lokal,
 * dan kesiapan pemakaian di SATUSEHAT (Condition.code, system ICD-10).
 */
function dxToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    $user = User::factory()->role($role)->create(['username' => 'dx_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
}

function dxReset(): void
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
}

function dxCode(string $kode, string $nama, array $o = []): Icd10Code
{
    return Icd10Code::query()->create([
        'kode' => $kode, 'terminologi' => 'ICD-10-WHO', 'versi' => 'ICD10_2010', 'nama' => $nama, ...$o,
    ]);
}

it('menormalkan dan memvalidasi format kode ICD-10', function () {
    expect(Icd10::normalize(' a00.0 '))->toBe('A00.0')
        ->and(Icd10::normalize('A000'))->toBe('A00.0')
        ->and(Icd10::normalize('A17.0†'))->toBe('A17.0')
        ->and(Icd10::normalize('G01*'))->toBe('G01')
        ->and(Icd10::isValid('A00'))->toBeTrue()
        ->and(Icd10::isValid('U07.1'))->toBeTrue()
        ->and(Icd10::isValid('B20-B24'))->toBeFalse()
        ->and(Icd10::isValid('100.0'))->toBeFalse();
});

it('wajib login dan hanya admin yang boleh mengubah', function () {
    $this->getJson('/api/master-diagnosis')->assertUnauthorized();

    $dokter = dxToken(UserRole::Dokter);
    $this->withToken($dokter)->getJson('/api/master-diagnosis')->assertOk();
    $this->withToken($dokter)->postJson('/api/master-diagnosis', [
        'kode' => 'A00', 'terminologi' => 'ICD-10-WHO', 'versi' => 'ICD10_2010', 'diagnosis' => 'Cholera',
    ])->assertForbidden();

    $farmasi = dxToken(UserRole::Farmasi);
    dxReset();
    $this->withToken($farmasi)->getJson('/api/master-diagnosis')->assertForbidden();
});

it('menambah, mencegah duplikat, dan mengunci identitas kode saat diubah', function () {
    $token = dxToken();

    $res = $this->withToken($token)->postJson('/api/master-diagnosis', [
        'kode' => 'a011', 'terminologi' => 'ICD-10-WHO', 'versi' => 'ICD10_2010',
        'diagnosis' => 'Paratyphoid fever A', 'mappingStatus' => 'tervalidasi_lokal',
    ])->assertCreated();

    $res->assertJsonPath('data.kode', 'A01.1')
        ->assertJsonPath('data.status', 'aktif')
        ->assertJsonPath('data.mappingStatus', 'tervalidasi_lokal')
        ->assertJsonPath('data.satuSehat.status', 'siap')
        ->assertJsonPath('data.satuSehat.coding.system', 'http://hl7.org/fhir/sid/icd-10')
        ->assertJsonPath('data.satuSehat.coding.code', 'A01.1');
    $id = $res->json('data.id');

    $this->withToken($token)->postJson('/api/master-diagnosis', [
        'kode' => 'A01.1', 'terminologi' => 'ICD-10-WHO', 'versi' => 'ICD10_2010', 'diagnosis' => 'Lain',
    ])->assertUnprocessable()->assertJsonValidationErrors('kode');

    $this->withToken($token)->postJson('/api/master-diagnosis', [
        'kode' => 'B20-B24', 'terminologi' => 'ICD-10-WHO', 'versi' => 'ICD10_2010', 'diagnosis' => 'HIV',
    ])->assertUnprocessable()->assertJsonValidationErrors('kode');

    $this->withToken($token)->putJson("/api/master-diagnosis/$id", ['kode' => 'A02', 'diagnosis' => 'X'])
        ->assertUnprocessable()->assertJsonValidationErrors('kode');

    // Display berubah tanpa status mapping -> validasi lokal gugur.
    $this->withToken($token)->putJson("/api/master-diagnosis/$id", ['diagnosis' => 'Paratyphoid fever A (rev)'])
        ->assertOk()->assertJsonPath('data.mappingStatus', 'belum_dipetakan');

    expect(AuditLog::query()->where('action', 'diagnosis.icd10.update')->exists())->toBeTrue();
});

it('menonaktifkan tanpa hapus dan melaporkan kendala SATUSEHAT', function () {
    $token = dxToken();
    $kategori = dxCode('A00', 'Cholera');
    dxCode('A00.0', 'Cholera due to Vibrio cholerae 01, biovar cholerae');

    $this->withToken($token)->getJson("/api/master-diagnosis/{$kategori->id}/satusehat")
        ->assertOk()
        ->assertJsonPath('status', 'siap')
        ->assertJsonPath('fhir.condition.category.0.coding.0.code', 'encounter-diagnosis')
        ->assertJsonPath('fhir.condition.code.coding.0.code', 'A00')
        ->assertJson(fn ($j) => $j->where('peringatan', fn ($p) => collect($p)->contains(fn ($s) => str_contains($s, 'subkode')))->etc());

    $this->withToken($token)->patchJson("/api/master-diagnosis/{$kategori->id}/status", ['aktif' => false])
        ->assertOk()->assertJsonPath('data.status', 'nonaktif')
        ->assertJsonPath('data.satuSehat.status', 'perlu_dilengkapi');

    $this->withToken($token)->patchJson("/api/master-diagnosis/{$kategori->id}/mapping", ['mappingStatus' => 'tervalidasi_lokal'])
        ->assertOk()->assertJsonPath('data.mappingStatus', 'tervalidasi_lokal');

    $this->withToken($token)->deleteJson("/api/master-diagnosis/{$kategori->id}")->assertStatus(405);
    expect(Icd10Code::query()->count())->toBe(2);
});

it('mencari, memfilter, dan mengurutkan di server', function () {
    $token = dxToken(UserRole::Perawat);
    dxCode('A00', 'Cholera');
    dxCode('J06.9', 'Acute upper respiratory infection, unspecified');
    dxCode('I10', 'Essential (primary) hypertension', ['is_active' => false]);

    $this->withToken($token)->getJson('/api/master-diagnosis?q=hypert')
        ->assertOk()->assertJsonPath('meta.totalData', 1)->assertJsonPath('data.0.kode', 'I10');
    $this->withToken($token)->getJson('/api/master-diagnosis?status=aktif&urut=kode&arah=desc')
        ->assertJsonPath('meta.totalData', 2)->assertJsonPath('data.0.kode', 'J06.9');
    $this->withToken($token)->getJson('/api/master-diagnosis?q=%25')->assertJsonPath('meta.totalData', 0);
});

it('mengimpor batch: membuat, memperbarui, dan melaporkan baris gagal', function () {
    $token = dxToken();
    dxCode('A00', 'Cholera', ['mapping_status' => 'tervalidasi_lokal']);

    $res = $this->withToken($token)->postJson('/api/master-diagnosis/import', ['rows' => [
        ['baris' => 2, 'kode' => 'A00', 'diagnosis' => 'Cholera (updated)'],
        ['baris' => 3, 'kode' => 'A000', 'diagnosis' => 'Cholera due to Vibrio cholerae 01, biovar cholerae'],
        ['baris' => 4, 'kode' => 'A01.0†', 'diagnosis' => 'Typhoid fever', 'status' => 'nonaktif'],
        ['baris' => 5, 'kode' => 'XYZ', 'diagnosis' => 'Salah'],
        ['baris' => 6, 'kode' => 'A02.0', 'diagnosis' => ''],
    ]])->assertOk();

    $res->assertJsonPath('data.dibuat', 2)
        ->assertJsonPath('data.diperbarui', 1)
        ->assertJsonPath('data.gagal.0.baris', 5)
        ->assertJsonPath('data.gagal.1.baris', 6);

    expect(Icd10Code::query()->where('kode', 'A00')->first()->mapping_status->value)->toBe('belum_dipetakan')
        ->and(Icd10Code::query()->where('kode', 'A01.0')->first()->is_active)->toBeFalse()
        ->and(Icd10Code::query()->where('kode', 'A00.0')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'diagnosis.icd10.import')->exists())->toBeTrue();

    $dokter = dxToken(UserRole::Dokter);
    dxReset();
    $this->withToken($dokter)->postJson('/api/master-diagnosis/import', ['rows' => [['kode' => 'A00']]])
        ->assertForbidden();
});

it('mengekspor CSV aman dari formula injection', function () {
    $token = dxToken();
    dxCode('A00', '=HYPERLINK("x")');

    $csv = $this->withToken($token)->get('/api/master-diagnosis/ekspor')->assertOk()->streamedContent();

    expect($csv)->toContain('kode,terminologi,versi,diagnosis')
        ->and($csv)->toContain("'=HYPERLINK");
});
