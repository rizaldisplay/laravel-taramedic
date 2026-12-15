<?php

use App\Enums\Appointment\AppointmentStatus;
use App\Enums\UserRole;
use App\Events\VisitRegistered;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Support\Fhir\AppointmentFhirMapper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Penjadwalan kunjungan: slot dari jadwal praktik SDMK, struktur FHIR Appointment.
 * Waktu dibekukan: Senin 07-12-2026 07:00 WIB; jadwal dokter Selasa 08:00–10:00, istirahat 09:00–09:30,
 * slot 30 menit, kuota 3 -> slot 08:00, 08:30, 09:30.
 */
beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 7)->setTime(7, 0));
    $this->selasa = '2026-12-08';
});

function aptToken(UserRole $role = UserRole::Perawat): string
{
    $user = User::factory()->role($role)->create(['username' => 'apt_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
}

/** @return array{poli:int, dokter:int, patient:Patient} */
function aptFixture(array $patientAttrs = []): array
{
    $ts = ['created_at' => now(), 'updated_at' => now()];
    $poli = DB::table('polis')->insertGetId(['name' => 'Poli Umum', 'kode' => 'PU', 'is_active' => true, ...$ts]);
    $facility = DB::table('facilities')->insertGetId(['name' => 'Klinik', 'is_active' => true, ...$ts]);

    $worker = DB::table('health_workers')->insertGetId([
        'sdmk_code' => 'SDMK-000001', 'nik' => '3201010101990001', 'nama_lengkap' => 'Dokter Jadwal',
        'tanggal_lahir' => '1985-01-01', 'jenis_kelamin' => 'Perempuan', 'nomor_hp' => '081299990001',
        'alamat_lengkap' => 'Jl. Contoh', 'province_code' => '32', 'regency_code' => '32.01',
        'district_code' => '32.01.01', 'village_code' => '32.01.01.2001', 'province_name' => 'Jawa Barat',
        'regency_name' => 'Kab. Bogor', 'district_name' => 'Cibinong', 'village_name' => 'Pakansari',
        'nama_kontak_darurat' => 'Kontak', 'hubungan_kontak_darurat' => 'Saudara', 'nomor_hp_kontak_darurat' => '081299990002',
        'status' => 'Aktif', 'license_status' => 'Aktif', 'ihs_number' => '10009880728', ...$ts,
    ]);
    DB::table('worker_placements')->insert([
        'health_worker_id' => $worker, 'facility_id' => $facility, 'poli_id' => $poli, 'peran' => 'Dokter',
        'status' => 'Aktif', 'tanggal_mulai' => '2026-01-01', ...$ts,
    ]);
    DB::table('worker_schedule_days')->insert([
        'health_worker_id' => $worker, 'hari' => 'Selasa', 'aktif' => true, 'jam_mulai' => '08:00', 'jam_selesai' => '10:00',
        'durasi_slot' => 30, 'kuota' => 3, 'istirahat_mulai' => '09:00', 'istirahat_selesai' => '09:30', 'status' => 'Aktif', ...$ts,
    ]);
    $dokter = DB::table('doctors')->insertGetId(['name' => 'dr. Jadwal', 'poli_id' => $poli, 'health_worker_id' => $worker, 'is_active' => true, ...$ts]);

    $patient = Patient::query()->create([
        'nomor_rm' => 'RM00000099', 'jenis_identitas' => 'NIK', 'nik' => '3201010101000099',
        'nama_lengkap' => 'Pasien Jadwal', 'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'Laki-laki',
        'alamat_lengkap' => 'Jl. Contoh', 'province_code' => '32', 'regency_code' => '32.01',
        'district_code' => '32.01.01', 'village_code' => '32.01.01.2001', 'nomor_hp' => '081200000099',
        ...$patientAttrs,
    ]);

    return ['poli' => $poli, 'dokter' => $dokter, 'patient' => $patient];
}

function aptPayload(array $f, array $o = []): array
{
    return [
        'patientId' => $f['patient']->id, 'poliId' => $f['poli'], 'dokterId' => $f['dokter'],
        'jenis' => 'FOLLOWUP', 'tanggal' => '2026-12-08', 'jamMulai' => '08:00', 'catatan' => 'Kontrol 1 minggu',
        ...$o,
    ];
}

it('menolak tanpa token dan peran farmasi', function () {
    $this->getJson('/api/appointments')->assertUnauthorized();

    $token = aptToken(UserRole::Farmasi);
    $this->withToken($token)->getJson('/api/appointments')->assertForbidden();
    $this->withToken($token)->getJson('/api/appointments/options')->assertForbidden();
});

it('dokter boleh melihat tetapi tidak boleh membuat jadwal', function () {
    $f = aptFixture();
    $token = aptToken(UserRole::Dokter);

    $this->withToken($token)->getJson('/api/appointments?tanggal='.$this->selasa)->assertOk();
    $this->withToken($token)->postJson('/api/appointments', aptPayload($f))->assertForbidden();
});

it('membentuk slot dari jadwal praktik SDMK (durasi, istirahat)', function () {
    $f = aptFixture();
    $token = aptToken();

    $res = $this->withToken($token)
        ->getJson("/api/appointments/slots?dokterId={$f['dokter']}&tanggal={$this->selasa}")
        ->assertOk()
        ->assertJsonPath('hari', 'Selasa')
        ->assertJsonPath('jadwal.durasi', 30)
        ->assertJsonPath('jadwal.kuota', 3);

    expect(collect($res->json('slots'))->pluck('jamMulai')->all())->toBe(['08:00', '08:30', '09:30'])
        ->and(collect($res->json('slots'))->pluck('status')->unique()->all())->toBe(['free']);

    // Rabu tidak ada jadwal
    $this->withToken($token)->getJson("/api/appointments/slots?dokterId={$f['dokter']}&tanggal=2026-12-09")
        ->assertOk()->assertJsonPath('jadwal', null)->assertJsonPath('slots', []);
});

it('membuat jadwal, menandai slot terisi, dan menolak pemesanan ganda', function () {
    $f = aptFixture();
    $token = aptToken();

    $this->withToken($token)->postJson('/api/appointments', aptPayload($f))
        ->assertCreated()
        ->assertJsonPath('status', 'booked')
        ->assertJsonPath('statusLabel', 'Terjadwal')
        ->assertJsonPath('jenisLabel', 'Kontrol Ulang')
        ->assertJsonPath('jamSelesai', '08:30')
        ->assertJsonPath('pasien.nomorRM', 'RM00000099')
        ->assertJsonMissingPath('pasien.nik');

    $slots = $this->withToken($token)->getJson("/api/appointments/slots?dokterId={$f['dokter']}&tanggal={$this->selasa}")->json('slots');
    expect($slots[0]['status'])->toBe('busy');

    // Slot sama oleh pasien lain
    $lain = Patient::query()->create([...$f['patient']->only(['jenis_identitas', 'tanggal_lahir', 'jenis_kelamin', 'alamat_lengkap', 'province_code', 'regency_code', 'district_code', 'village_code']),
        'nomor_rm' => 'RM00000100', 'nik' => '3201010101000100', 'nama_lengkap' => 'Pasien Lain', 'nomor_hp' => '081200000100']);
    $this->withToken($token)->postJson('/api/appointments', aptPayload($f, ['patientId' => $lain->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('jamMulai');

    // Pasien sama, poli & tanggal sama, slot lain
    $this->withToken($token)->postJson('/api/appointments', aptPayload($f, ['jamMulai' => '08:30']))
        ->assertUnprocessable()->assertJsonValidationErrors('tanggal');
});

it('menolak slot di luar jadwal, tanggal lampau, lebih dari 12 bulan, dan pasien nonaktif', function () {
    $f = aptFixture(['is_active' => false]);
    $token = aptToken();

    $this->withToken($token)->postJson('/api/appointments', aptPayload($f, ['tanggal' => '2026-12-06', 'jenis' => 'X']))
        ->assertUnprocessable()->assertJsonValidationErrors(['patientId', 'tanggal', 'jenis']);
    $this->withToken($token)->postJson('/api/appointments', aptPayload($f, ['tanggal' => '2027-12-14']))
        ->assertUnprocessable()->assertJsonValidationErrors('tanggal');

    $f['patient']->update(['is_active' => true]);
    $this->withToken($token)->postJson('/api/appointments', aptPayload($f, ['jamMulai' => '09:00'])) // jam istirahat
        ->assertUnprocessable()->assertJsonValidationErrors('jamMulai');

    expect(Appointment::query()->count())->toBe(0);
});

it('membatalkan jadwal dan membebaskan slotnya', function () {
    $f = aptFixture();
    $token = aptToken();
    $id = $this->withToken($token)->postJson('/api/appointments', aptPayload($f))->json('id');

    $this->withToken($token)->patchJson("/api/appointments/{$id}/cancel", [])->assertUnprocessable();
    $this->withToken($token)->patchJson("/api/appointments/{$id}/cancel", ['alasan' => 'Pasien minta ganti hari'])
        ->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('alasanBatal', 'Pasien minta ganti hari');
    $this->withToken($token)->patchJson("/api/appointments/{$id}/cancel", ['alasan' => 'Lagi'])
        ->assertUnprocessable();

    // Slot bisa dipesan lagi
    $this->withToken($token)->postJson('/api/appointments', aptPayload($f))->assertCreated();
});

it('menampilkan daftar per tanggal dan ringkasan', function () {
    $f = aptFixture();
    $token = aptToken();
    $this->withToken($token)->postJson('/api/appointments', aptPayload($f))->assertCreated();

    $this->withToken($token)->getJson("/api/appointments?tanggal={$this->selasa}&q=jadwal")
        ->assertOk()->assertJsonPath('meta.totalData', 1)->assertJsonPath('data.0.pasien.nama', 'Pasien Jadwal');
    $this->withToken($token)->getJson("/api/appointments?tanggal={$this->selasa}&status=cancelled")
        ->assertOk()->assertJsonPath('meta.totalData', 0);

    $this->withToken($token)->getJson('/api/appointments/ringkasan')
        ->assertOk()->assertJsonPath('totalHariIni', 0)->assertJsonPath('totalMendatang', 1);
});

it('kunjungan yang didaftarkan menandai jadwal Hadir; jadwal lewat menjadi Tidak Hadir', function () {
    $f = aptFixture();
    $token = aptToken();
    $hadir = $this->withToken($token)->postJson('/api/appointments', aptPayload($f))->json('id');
    $absen = $this->withToken($token)->postJson('/api/appointments', aptPayload($f, ['poliId' => $f['poli'], 'jamMulai' => '08:30', 'patientId' => Patient::query()->create([
        ...$f['patient']->only(['jenis_identitas', 'tanggal_lahir', 'jenis_kelamin', 'alamat_lengkap', 'province_code', 'regency_code', 'district_code', 'village_code']),
        'nomor_rm' => 'RM00000101', 'nik' => '3201010101000101', 'nama_lengkap' => 'Pasien Absen', 'nomor_hp' => '081200000101'])->id]))->json('id');

    $this->travelTo(now()->setDate(2026, 12, 8)->setTime(8, 5));
    $location = DB::table('service_locations')->insertGetId(['name' => 'Ruang 1', 'kode' => 'R1', 'tipe' => 'Ruangan', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $visit = Visit::query()->create([
        'nomor_kunjungan' => 'KJ20261208-0001', 'patient_id' => $f['patient']->id, 'poli_id' => $f['poli'], 'doctor_id' => $f['dokter'],
        'service_location_id' => $location, 'jenis_layanan' => 'Rawat Jalan', 'cara_masuk' => 'Datang Sendiri', 'penjamin' => 'Umum',
        'jenis_pembayaran' => 'Tunai', 'prioritas' => 'Normal', 'counter_number' => 1, 'status' => 'Terdaftar',
        'registered_at' => now(), 'visit_date' => '2026-12-08',
    ]);
    VisitRegistered::dispatch($visit, null);

    expect(Appointment::query()->find($hadir))
        ->status->toBe(AppointmentStatus::Arrived)
        ->visit_id->toBe($visit->id);

    $this->travelTo(now()->setDate(2026, 12, 9)->setTime(1, 0));
    Artisan::call('appointments:mark-noshow');

    expect(Appointment::query()->find($absen)->status)->toBe(AppointmentStatus::NoShow)
        ->and(Appointment::query()->find($hadir)->status)->toBe(AppointmentStatus::Arrived);
});

it('memetakan jadwal ke FHIR Appointment SATUSEHAT', function () {
    config(['satusehat.organization_id' => 'ORG-1']);
    $f = aptFixture(['ihs_number' => 'P02478375538']);
    $id = $this->withToken(aptToken())->postJson('/api/appointments', aptPayload($f))->json('id');

    $a = Appointment::query()->with(['patient', 'doctor.healthWorker', 'location'])->find($id);
    $mapper = app(AppointmentFhirMapper::class);
    $fhir = $mapper->toResource($a);

    expect($fhir['resourceType'])->toBe('Appointment')
        ->and($fhir['status'])->toBe('booked')
        ->and($fhir['appointmentType']['coding'][0])->toMatchArray(['system' => 'http://terminology.hl7.org/CodeSystem/v2-0276', 'code' => 'FOLLOWUP'])
        ->and($fhir['start'])->toBe('2026-12-08T08:00:00+07:00')
        ->and($fhir['end'])->toBe('2026-12-08T08:30:00+07:00')
        ->and($fhir['minutesDuration'])->toBe(30)
        ->and($fhir['participant'][0]['actor']['reference'])->toBe('Patient/P02478375538')
        ->and($fhir['participant'][1]['actor']['reference'])->toBe('Practitioner/10009880728')
        ->and($mapper->missing($a))->toBe([]);
});

it('menolak jadwal baru untuk unit dengan mode layanan walk-in', function () {
    $f = aptFixture();
    $token = aptToken();
    DB::table('polis')->where('id', $f['poli'])->update(['mode_layanan' => 'walk_in']);

    $this->withToken($token)->postJson('/api/appointments', aptPayload($f))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['poliId']);

    DB::table('polis')->where('id', $f['poli'])->update(['mode_layanan' => 'terjadwal']);
    $this->withToken($token)->postJson('/api/appointments', aptPayload($f))->assertCreated();
});
