<?php

use App\Enums\Referral\ReferralStatus;
use App\Enums\UserRole;
use App\Events\VisitRegistered;
use App\Models\Patient;
use App\Models\Referral;
use App\Models\User;
use App\Models\Visit;
use App\Support\Fhir\ReferralFhirMapper;
use Illuminate\Support\Facades\DB;

/**
 * Rujukan pasien (FHIR ServiceRequest kategori Patient referral).
 */
beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 8)->setTime(9, 0));
    config(['doctors.allow_unlinked' => true]);
    $ts = ['created_at' => now(), 'updated_at' => now()];

    $this->poli = DB::table('polis')->insertGetId(['name' => 'Poli Anak', 'kode' => 'PA', 'is_active' => true, ...$ts]);
    $this->dokter = DB::table('doctors')->insertGetId(['name' => 'dr. Perujuk', 'poli_id' => $this->poli, 'is_active' => true, ...$ts]);
    $this->lokasi = DB::table('service_locations')->insertGetId(['name' => 'Ruang Anak', 'kode' => 'RA', 'tipe' => 'Ruangan', 'is_active' => true, ...$ts]);
    $this->pasien = Patient::query()->create([
        'nomor_rm' => 'RM00000301', 'jenis_identitas' => 'NIK', 'nik' => '3201010101000301', 'nama_lengkap' => 'Anak Rujukan',
        'tanggal_lahir' => '2018-01-01', 'jenis_kelamin' => 'Perempuan', 'alamat_lengkap' => 'Jl. Contoh',
        'province_code' => '32', 'regency_code' => '32.01', 'district_code' => '32.01.01', 'village_code' => '32.01.01.2001',
        'nomor_hp' => '081200000301', 'ihs_number' => 'P00000000301',
    ]);
});

function refToken(UserRole $role = UserRole::Perawat): string
{
    $user = User::factory()->role($role)->create(['username' => 'ref_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
}

function keluarPayload(array $o = []): array
{
    return [
        'arah' => 'keluar', 'patientId' => test()->pasien->id, 'dokterId' => test()->dokter, 'poliId' => test()->poli,
        'faskesNama' => 'RSUD Kota', 'faskesKode' => '3201011', 'faskesIhs' => '10000004', 'layananTujuan' => 'Spesialis Anak',
        'tanggalRujukan' => '2026-12-08', 'tanggalRencana' => '2026-12-10', 'prioritas' => 'urgent',
        'diagnosisKode' => 'j18.9', 'diagnosisNama' => 'Pneumonia, unspecified', 'alasan' => 'Sesak napas, perlu foto toraks dan evaluasi spesialis.',
        ...$o,
    ];
}

function masukPayload(array $o = []): array
{
    return [
        'arah' => 'masuk', 'patientId' => test()->pasien->id, 'poliId' => test()->poli, 'faskesNama' => 'Puskesmas Cibinong',
        'dokterEksternal' => 'dr. Puskesmas', 'nomorSuratAsal' => 'PKM/123/XII/2026', 'tanggalRujukan' => '2026-12-06',
        'tanggalDiterima' => '2026-12-08', 'prioritas' => 'routine', 'alasan' => 'Kontrol tumbuh kembang anak.',
        ...$o,
    ];
}

it('membatasi akses: tanpa token 401, farmasi 403', function () {
    $this->getJson('/api/referrals')->assertUnauthorized();

    $token = refToken(UserRole::Farmasi);
    $this->withToken($token)->getJson('/api/referrals')->assertForbidden();
    $this->withToken($token)->postJson('/api/referrals', masukPayload())->assertForbidden();
});

it('membuat rujukan keluar dengan diagnosis ICD-10', function () {
    $this->withToken(refToken(UserRole::Dokter))->postJson('/api/referrals', keluarPayload())
        ->assertCreated()
        ->assertJsonPath('arah', 'keluar')
        ->assertJsonPath('status', 'menunggu')
        ->assertJsonPath('diagnosis.kode', 'J18.9')
        ->assertJsonPath('prioritasLabel', 'Segera')
        ->assertJsonPath('dokter.nama', 'dr. Perujuk')
        ->assertJsonPath('pasien.nomorRM', 'RM00000301')
        ->assertJsonMissingPath('pasien.nik')
        ->assertJsonPath('satuSehat.dikirimKlinik', true);

    expect(Referral::query()->sole()->nomor)->toStartWith('RJK-20261208-');
});

it('memvalidasi aturan per arah rujukan', function () {
    $token = refToken();

    // Keluar wajib dokter, layanan tujuan, ICD-10 valid
    $this->withToken($token)->postJson('/api/referrals', keluarPayload(['dokterId' => null, 'layananTujuan' => '', 'diagnosisKode' => 'PNEUMONIA']))
        ->assertUnprocessable()->assertJsonValidationErrors(['dokterId', 'layananTujuan', 'diagnosisKode']);

    // Masuk wajib unit penerima & tanggal diterima, tidak boleh sebelum tanggal surat
    $this->withToken($token)->postJson('/api/referrals', masukPayload(['poliId' => null, 'tanggalDiterima' => '2026-12-01']))
        ->assertUnprocessable()->assertJsonValidationErrors(['poliId', 'tanggalDiterima']);

    // Tanggal di masa depan
    $this->withToken($token)->postJson('/api/referrals', masukPayload(['tanggalRujukan' => '2026-12-20']))
        ->assertUnprocessable()->assertJsonValidationErrors('tanggalRujukan');

    expect(Referral::query()->count())->toBe(0);
});

it('mengikuti alur status dan mewajibkan alasan penolakan', function () {
    $token = refToken();
    $id = $this->withToken($token)->postJson('/api/referrals', keluarPayload())->json('id');

    $this->withToken($token)->patchJson("/api/referrals/{$id}/status", ['status' => 'selesai'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->withToken($token)->patchJson("/api/referrals/{$id}/status", ['status' => 'ditolak'])
        ->assertUnprocessable()->assertJsonValidationErrors('alasan');

    $this->withToken($token)->patchJson("/api/referrals/{$id}/status", ['status' => 'diterima'])
        ->assertOk()->assertJsonPath('status', 'diterima')->assertJsonPath('statusBerikutnya.0.value', 'selesai');
    $this->withToken($token)->patchJson("/api/referrals/{$id}/status", ['status' => 'selesai'])
        ->assertOk()->assertJsonPath('statusBerikutnya', []);
});

it('rujukan masuk otomatis diterima saat pasien didaftarkan kunjungan di unit penerima', function () {
    $id = $this->withToken(refToken())->postJson('/api/referrals', masukPayload())->assertCreated()->json('id');

    $visit = Visit::query()->create([
        'nomor_kunjungan' => 'KJ20261208-0009', 'patient_id' => $this->pasien->id, 'poli_id' => $this->poli,
        'doctor_id' => $this->dokter, 'service_location_id' => $this->lokasi, 'jenis_layanan' => 'Rawat Jalan',
        'cara_masuk' => 'Rujukan Faskes Tingkat Pertama', 'penjamin' => 'Umum', 'jenis_pembayaran' => 'Tunai',
        'prioritas' => 'Normal', 'counter_number' => 1, 'status' => 'Terdaftar', 'registered_at' => now(), 'visit_date' => '2026-12-08',
    ]);
    VisitRegistered::dispatch($visit, null);

    $r = Referral::query()->find($id);
    expect($r->status)->toBe(ReferralStatus::Diterima)->and($r->visit_id)->toBe($visit->id);
});

it('rujukan balik menautkan rujukan asal dan menyelesaikannya', function () {
    $token = refToken();
    $masuk = $this->withToken($token)->postJson('/api/referrals', masukPayload())->json('id');
    $this->withToken($token)->patchJson("/api/referrals/{$masuk}/status", ['status' => 'diterima'])->assertOk();

    $this->withToken($token)->postJson('/api/referrals', keluarPayload(['rujukanAsalId' => $masuk, 'faskesNama' => 'Puskesmas Cibinong']))
        ->assertCreated()->assertJsonPath('isRujukanBalik', true)->assertJsonPath('rujukanAsal.id', $masuk);

    expect(Referral::query()->find($masuk)->status)->toBe(ReferralStatus::Selesai);

    // Rujukan asal arah yang sama ditolak
    $this->withToken($token)->postJson('/api/referrals', masukPayload(['rujukanAsalId' => $masuk]))
        ->assertUnprocessable()->assertJsonValidationErrors('rujukanAsalId');
});

it('daftar per tab, pencarian, dan ringkasan', function () {
    $token = refToken();
    $this->withToken($token)->postJson('/api/referrals', masukPayload())->assertCreated();
    $k = $this->withToken($token)->postJson('/api/referrals', keluarPayload())->json('id');
    $this->withToken($token)->patchJson("/api/referrals/{$k}/status", ['status' => 'dibatalkan', 'alasan' => 'Pasien menolak dirujuk'])->assertOk();

    $this->withToken($token)->getJson('/api/referrals?tab=masuk')->assertOk()->assertJsonPath('meta.totalData', 1);
    $this->withToken($token)->getJson('/api/referrals?tab=keluar')->assertOk()->assertJsonPath('meta.totalData', 0);
    $this->withToken($token)->getJson('/api/referrals?tab=riwayat&q=j18')->assertOk()
        ->assertJsonPath('meta.totalData', 1)->assertJsonPath('data.0.alasanStatus', 'Pasien menolak dirujuk')
        ->assertJsonPath('ringkasan', ['masuk' => 1, 'keluar' => 0, 'riwayat' => 1, 'rujukanBalik' => 0]);
});

it('memetakan rujukan keluar ke FHIR ServiceRequest SATUSEHAT', function () {
    config(['satusehat.organization_id' => 'ORG-1']);
    $id = $this->withToken(refToken())->postJson('/api/referrals', keluarPayload())->json('id');

    $r = Referral::query()->with(['patient', 'doctor.healthWorker', 'asal'])->find($id);
    $mapper = app(ReferralFhirMapper::class);
    $fhir = $mapper->toResource($r);

    expect($fhir)->toMatchArray(['resourceType' => 'ServiceRequest', 'status' => 'active', 'intent' => 'order', 'priority' => 'urgent', 'authoredOn' => '2026-12-08', 'occurrenceDateTime' => '2026-12-10'])
        ->and($fhir['category'][0]['coding'][0]['code'])->toBe('3457005')
        ->and($fhir['reasonCode'][0]['coding'][0])->toMatchArray(['system' => 'http://hl7.org/fhir/sid/icd-10', 'code' => 'J18.9'])
        ->and($fhir['subject']['reference'])->toBe('Patient/P00000000301')
        ->and($fhir['performer'][0])->toBe(['reference' => 'Organization/10000004', 'display' => 'RSUD Kota'])
        // Dokter belum terhubung SDMK -> belum punya IHS
        ->and($mapper->missing($r))->toBe(['IHS dokter perujuk belum ada']);
});
