<?php

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Pendaftaran Rawat Jalan: daftar/cari pasien & tambah pasien baru.
 */
function patientToken(UserRole $role = UserRole::Perawat): string
{
    $user = User::factory()->role($role)->create(['username' => 'pas_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
}

function makePatient(array $attrs = []): Patient
{
    static $seq = 0;
    $seq++;

    return Patient::query()->create([
        'nomor_rm' => sprintf('RM%08d', $seq),
        'jenis_identitas' => 'NIK',
        'nik' => sprintf('32010101010%05d', $seq),
        'nama_lengkap' => "Pasien {$seq}",
        'tanggal_lahir' => '1990-01-01',
        'jenis_kelamin' => 'Laki-laki',
        'alamat_lengkap' => 'Jl. Contoh',
        'province_code' => '32', 'regency_code' => '32.01', 'district_code' => '32.01.01', 'village_code' => '32.01.01.2001',
        'nomor_hp' => '081200000'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT),
        ...$attrs,
    ]);
}

/** Wilayah.id tidak dipanggil di test: isi cache RegionService. */
function fakeRegions(): void
{
    Http::fake();
    Cache::put('regions:provinces:all', [['code' => '32', 'name' => 'Jawa Barat']]);
    Cache::put('regions:regencies:32', [['code' => '32.01', 'name' => 'Kab. Bogor']]);
    Cache::put('regions:districts:32.01', [['code' => '32.01.01', 'name' => 'Cibinong']]);
    Cache::put('regions:villages:32.01.01', [['code' => '32.01.01.2001', 'name' => 'Pakansari']]);
}

function newPatientPayload(array $overrides = []): array
{
    return [
        'jenisIdentitas' => 'NIK',
        'nik' => '3201010101990001',
        'namaLengkap' => 'Siti Aminah',
        'tanggalLahir' => '1995-04-12',
        'jenisKelamin' => 'Perempuan',
        'alamatLengkap' => 'Jl. Melati 1',
        'provinsi' => '32', 'kabupatenKota' => '32.01', 'kecamatan' => '32.01.01', 'desaKelurahan' => '32.01.01.2001',
        'nomorHP' => '081234567890',
        'kewarganegaraan' => 'WNI',
        ...$overrides,
    ];
}

// ---------------------------------------------------------------- daftar pasien

it('lists real patients with masked NIK and phone plus summary cards', function () {
    makePatient(['nama_lengkap' => 'Neneng Aini', 'nik' => '3209306312910002', 'nomor_hp' => '081314390562']);
    makePatient(['is_active' => false]);

    $response = test()->withToken(patientToken())->getJson('/api/patients')->assertOk();

    expect($response->json('meta.totalData'))->toBe(2)
        ->and($response->json('ringkasan'))->toBe(['total' => 2, 'aktif' => 1, 'tidakAktif' => 1, 'belumBerkunjung' => 2, 'baruBulanIni' => 2, 'terhubungSatuSehat' => 0]);

    $neneng = collect($response->json('data'))->firstWhere('namaLengkap', 'Neneng Aini');
    expect($neneng['nik'])->not->toContain('3209306312910002')
        ->and($neneng['nomorHP'])->not->toBe('081314390562');
});

it('searches case-insensitively by name, RM, NIK and phone', function (string $query) {
    makePatient(['nama_lengkap' => 'Neneng Aini', 'nomor_rm' => 'RM00000099', 'nik' => '3209306312910002', 'nomor_hp' => '081314390562']);
    makePatient(['nama_lengkap' => 'Budi']);

    test()->withToken(patientToken())->getJson('/api/patients?query='.$query)
        ->assertOk()
        ->assertJsonPath('meta.totalData', 1)
        ->assertJsonPath('data.0.namaLengkap', 'Neneng Aini');
})->with(['neneng', 'NENENG', 'aini', 'rm00000099', '320930', '0813143']);

it('filters by status and gender', function () {
    makePatient(['jenis_kelamin' => 'Perempuan']);
    makePatient(['jenis_kelamin' => 'Laki-laki', 'is_active' => false]);
    $token = patientToken();

    test()->withToken($token)->getJson('/api/patients?jenisKelamin=Perempuan')->assertJsonPath('meta.totalData', 1);
    test()->withToken($token)->getJson('/api/patients?status=nonaktif')->assertJsonPath('meta.totalData', 1);
    test()->withToken($token)->getJson('/api/patients?status=semua')->assertUnprocessable();
});

// ---------------------------------------------------------------- hak akses

it('requires login and a clinical role for patient data', function () {
    $patient = makePatient();

    test()->getJson('/api/patients')->assertUnauthorized();

    $farmasi = patientToken(UserRole::Farmasi);
    test()->withToken($farmasi)->getJson('/api/patients')->assertForbidden();
    test()->withToken($farmasi)->getJson("/api/patients/{$patient->id}")->assertForbidden();
    test()->withToken($farmasi)->getJson('/api/patients/check-nik/3201010101990001')->assertForbidden();
});

it('lets dokter view but not register patients', function () {
    fakeRegions();
    $token = patientToken(UserRole::Dokter);

    test()->withToken($token)->getJson('/api/patients')->assertOk();
    test()->withToken($token)->postJson('/api/patients', newPatientPayload())->assertForbidden();
});

// ---------------------------------------------------------------- tambah pasien

it('registers a new patient with a generated RM number', function () {
    fakeRegions();

    $response = test()->withToken(patientToken())->postJson('/api/patients', newPatientPayload())
        ->assertCreated()
        ->assertJsonPath('namaLengkap', 'Siti Aminah');

    expect($response->json('nomorRM'))->not->toBeEmpty()
        ->and(Patient::query()->where('nik', '3201010101990001')->value('province_name'))->toBe('Jawa Barat');
});

it('rejects invalid or duplicate patient data with field errors', function () {
    fakeRegions();
    $token = patientToken();
    makePatient(['nik' => '3201010101990001']);

    test()->withToken($token)->postJson('/api/patients', newPatientPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('nik');

    test()->withToken($token)->postJson('/api/patients', newPatientPayload([
        'nik' => '123', 'nomorHP' => '12345', 'tanggalLahir' => '2999-01-01', 'kecamatan' => '99.99.99',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['nik', 'nomorHP', 'tanggalLahir', 'kecamatan']);
});

// ---------------------------------------------------------------- cek NIK

it('reveals only minimal identity when a NIK is already registered', function () {
    $patient = makePatient(['nik' => '3201010101990001', 'nama_lengkap' => 'Siti Aminah']);
    $token = patientToken();

    $body = test()->withToken($token)->getJson('/api/patients/check-nik/3201010101990001')
        ->assertOk()->assertJsonPath('terdaftar', true)->json('pasien');

    expect(array_keys($body))->toEqualCanonicalizing(['id', 'nomorRM', 'namaLengkap']);

    // Mode ubah data: NIK milik pasien itu sendiri bukan duplikat
    test()->withToken($token)->getJson("/api/patients/check-nik/3201010101990001?exceptId={$patient->id}")
        ->assertOk()->assertJsonPath('terdaftar', false);
});
