<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\User;
use App\Support\Fhir\PatientFhirMapper;
use App\Support\NikStructure;

/**
 * Master Data Pasien: filter, kesiapan SATUSEHAT, dan nonaktif (tanpa hapus).
 */
function mpToken(UserRole $role = UserRole::Admin): string
{
    $user = User::factory()->role($role)->create(['username' => 'mp_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
}

function mpPatient(array $attrs = []): Patient
{
    static $seq = 0;
    $seq++;

    return Patient::query()->create([
        'nomor_rm' => sprintf('MP%08d', $seq),
        'jenis_identitas' => 'NIK',
        // 12-04-95, perempuan (12 + 40 = 52)
        'nik' => sprintf('320101520495%04d', $seq),
        'nama_lengkap' => "Pasien MP {$seq}",
        'tanggal_lahir' => '1995-04-12',
        'jenis_kelamin' => 'Perempuan',
        'alamat_lengkap' => 'Jl. Melati 1',
        'province_code' => '32', 'regency_code' => '32.01', 'district_code' => '32.01.01', 'village_code' => '32.01.01.2001',
        'regency_name' => 'Kab. Bogor',
        'rt' => '001', 'rw' => '002',
        'nomor_hp' => '0812000001'.str_pad((string) $seq, 2, '0', STR_PAD_LEFT),
        'status_perkawinan' => 'Kawin',
        'kewarganegaraan' => 'WNI',
        ...$attrs,
    ]);
}

it('memeriksa struktur NIK dan kecocokannya dengan tanggal lahir & jenis kelamin', function () {
    expect(NikStructure::isValid('3201015204950001'))->toBeTrue()
        ->and(NikStructure::isValid('3201019904950001'))->toBeFalse()   // tanggal 99
        ->and(NikStructure::isValid('0901015204950001'))->toBeFalse()   // kode provinsi < 11
        ->and(NikStructure::isValid('3201015204950000'))->toBeFalse()   // nomor urut 0000
        ->and(NikStructure::isValid('32010152049500'))->toBeFalse();

    $p = mpPatient();
    expect(NikStructure::mismatch($p->nik, $p->tanggal_lahir, $p->jenis_kelamin))->toBeFalse();

    $p->jenis_kelamin = 'Laki-laki';
    expect(NikStructure::mismatch($p->nik, $p->tanggal_lahir, $p->jenis_kelamin))->toBeTrue();
});

it('membentuk resource FHIR Patient sesuai profil SATUSEHAT', function () {
    $p = mpPatient(['nomor_kk' => '3201010101010001', 'nama_kontak_darurat' => 'Budi', 'hubungan_kontak_darurat' => 'Suami']);
    $mapper = app(PatientFhirMapper::class);
    $r = $mapper->toResource($p);

    expect($r['resourceType'])->toBe('Patient')
        ->and($r['gender'])->toBe('female')
        ->and($r['birthDate'])->toBe('1995-04-12')
        ->and(collect($r['identifier'])->pluck('system')->all())->toBe([PatientFhirMapper::NIK_SYSTEM, PatientFhirMapper::KK_SYSTEM])
        ->and($r['maritalStatus']['coding'][0]['code'])->toBe('M')
        ->and($r['contact'][0]['relationship'][0]['coding'][0]['code'])->toBe('C');

    $admin = collect($r['address'][0]['extension'][0]['extension'])->pluck('valueCode', 'url');
    expect($admin['city'])->toBe('3201')->and($admin['village'])->toBe('3201012001')->and($admin['rt'])->toBe('001');

    expect($mapper->missing($p))->toBe([])->and($mapper->status($p))->toBe('siap');
    expect(mpPatient(['ihs_number' => 'P0000000001'])->ihs_number)->not->toBeNull();
    expect($mapper->status(Patient::query()->where('ihs_number', 'P0000000001')->first()))->toBe('terhubung');
});

it('melaporkan kendala & peringatan kesiapan SATUSEHAT', function () {
    $mapper = app(PatientFhirMapper::class);

    $tanpaNik = mpPatient(['jenis_identitas' => 'TANPA_NIK', 'nik' => null]);
    expect($mapper->status($tanpaNik))->toBe('perlu_dilengkapi')
        ->and($mapper->missing($tanpaNik))->toHaveCount(1);

    $nikRusak = mpPatient(['nik' => '3201019904950001']);
    expect($mapper->status($nikRusak))->toBe('perlu_dilengkapi');

    $tidakCocok = mpPatient(['tanggal_lahir' => '1996-04-12']);
    expect($mapper->missing($tidakCocok))->toBe([])
        ->and(implode(' ', $mapper->warnings($tidakCocok)))->toContain('tidak cocok dengan struktur NIK');
});

it('GET /patients/{id}/satusehat butuh izin lihat dan dicatat di audit log', function () {
    $p = mpPatient();

    $this->getJson("/api/patients/{$p->id}/satusehat")->assertUnauthorized();
    $this->withToken(mpToken(UserRole::Farmasi))->getJson("/api/patients/{$p->id}/satusehat")->assertForbidden();
});

it('mengembalikan kesiapan & pratinjau FHIR', function () {
    $p = mpPatient();

    $this->withToken(mpToken(UserRole::Dokter))->getJson("/api/patients/{$p->id}/satusehat")
        ->assertOk()
        ->assertJsonPath('status', 'siap')
        ->assertJsonPath('kendala', [])
        ->assertJsonPath('resource.resourceType', 'Patient');

    expect(AuditLog::query()->where('action', 'patient.satusehat.view')->count())->toBe(1);
});

it('memfilter daftar pasien berdasarkan SATUSEHAT, usia, dan urutan', function () {
    mpPatient(['nama_lengkap' => 'Anak', 'tanggal_lahir' => now()->subYears(5)->toDateString()]);
    mpPatient(['nama_lengkap' => 'Lansia', 'tanggal_lahir' => now()->subYears(70)->toDateString(), 'ihs_number' => 'P1']);
    mpPatient(['nama_lengkap' => 'Dewasa', 'tanggal_lahir' => now()->subYears(30)->toDateString()]);
    $token = mpToken();

    $this->withToken($token)->getJson('/api/patients?usia=anak')->assertJsonCount(1, 'data')->assertJsonPath('data.0.namaLengkap', 'Anak');
    $this->withToken($token)->getJson('/api/patients?usia=lansia')->assertJsonCount(1, 'data')->assertJsonPath('data.0.namaLengkap', 'Lansia');
    $this->withToken($token)->getJson('/api/patients?usia=dewasa')->assertJsonCount(1, 'data')->assertJsonPath('data.0.namaLengkap', 'Dewasa');
    $this->withToken($token)->getJson('/api/patients?satusehat=terhubung')->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.satuSehat.kesiapan', 'terhubung');
    $this->withToken($token)->getJson('/api/patients?satusehat=belum')->assertJsonCount(2, 'data');
    $this->withToken($token)->getJson('/api/patients?urut=nama_desc')->assertJsonPath('data.0.namaLengkap', 'Lansia');
    $this->withToken($token)->getJson('/api/patients?urut=acak')->assertUnprocessable();

    $this->withToken($token)->getJson('/api/patients')
        ->assertJsonPath('ringkasan.baruBulanIni', 3)
        ->assertJsonPath('ringkasan.terhubungSatuSehat', 1);
});

it('menonaktifkan pasien dengan alasan, lalu mengaktifkan kembali', function () {
    $p = mpPatient();
    $token = mpToken(UserRole::Perawat);

    $this->withToken($token)->patchJson("/api/patients/{$p->id}/status", ['aktif' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('alasan');
    $this->withToken($token)->patchJson("/api/patients/{$p->id}/status", ['aktif' => false, 'alasan' => 'lainnya'])
        ->assertUnprocessable()->assertJsonValidationErrors('catatan');

    $this->withToken($token)->patchJson("/api/patients/{$p->id}/status", ['aktif' => false, 'alasan' => 'meninggal'])
        ->assertOk()
        ->assertJsonPath('data.isActive', false)
        ->assertJsonPath('data.nonaktif.alasan', 'meninggal');

    $p->refresh();
    expect($p->is_active)->toBeFalse()
        ->and(app(PatientFhirMapper::class)->toResource($p)['deceasedBoolean'])->toBeTrue()
        ->and(Patient::query()->whereKey($p->id)->exists())->toBeTrue();

    $this->withToken($token)->patchJson("/api/patients/{$p->id}/status", ['aktif' => false, 'alasan' => 'duplikat'])
        ->assertUnprocessable();

    $this->withToken($token)->patchJson("/api/patients/{$p->id}/status", ['aktif' => true])
        ->assertOk()->assertJsonPath('data.isActive', true)->assertJsonPath('data.nonaktif', null);

    expect($p->refresh()->alasan_nonaktif)->toBeNull()
        ->and(AuditLog::query()->whereIn('action', ['patient.deactivate', 'patient.activate'])->count())->toBe(2);
});

it('menolak perubahan status oleh dokter', function () {
    $p = mpPatient();

    $this->withToken(mpToken(UserRole::Dokter))->patchJson("/api/patients/{$p->id}/status", ['aktif' => false, 'alasan' => 'duplikat'])
        ->assertForbidden();
});
