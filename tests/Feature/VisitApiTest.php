<?php

use App\Enums\QueueTicketStatus;
use App\Enums\UserRole;
use App\Models\Counter;
use App\Models\Patient;
use App\Models\QueueTicket;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;

/**
 * Pendaftaran Rawat Jalan: daftarkan kunjungan (POST /api/visits) + opsi formulirnya.
 */
function visitToken(UserRole $role = UserRole::Perawat): string
{
    $user = User::factory()->role($role)->create(['username' => 'kj_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
}

/** @return array{patient: Patient, poli: int, dokter: int, lokasi: int, loket: Counter} */
function visitFixture(array $patientAttrs = []): array
{
    config(['doctors.allow_unlinked' => true]);

    $poli = DB::table('polis')->insertGetId(['name' => 'Poli Umum', 'kode' => 'PU', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $dokter = DB::table('doctors')->insertGetId(['name' => 'dr. Contoh', 'poli_id' => $poli, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $lokasi = DB::table('service_locations')->insertGetId(['name' => 'Ruang Periksa 1', 'kode' => 'RP1', 'tipe' => 'Ruangan', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('service_locations')->insert(['name' => 'Gedung A', 'kode' => 'GA', 'tipe' => 'Gedung', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    $patient = Patient::query()->create([
        'nomor_rm' => 'RM00000001',
        'jenis_identitas' => 'NIK',
        'nik' => '3201010101000001',
        'nama_lengkap' => 'Pasien Kunjungan',
        'tanggal_lahir' => '1990-01-01',
        'jenis_kelamin' => 'Laki-laki',
        'alamat_lengkap' => 'Jl. Contoh',
        'province_code' => '32', 'regency_code' => '32.01', 'district_code' => '32.01.01', 'village_code' => '32.01.01.2001',
        'nomor_hp' => '081200000001',
        ...$patientAttrs,
    ]);

    return ['patient' => $patient, 'poli' => $poli, 'dokter' => $dokter, 'lokasi' => $lokasi, 'loket' => Counter::factory()->create()];
}

/** Payload persis seperti visitSlice.registerVisit: nilai enum = teks opsi dropdown. */
function visitPayload(array $f, array $overrides = []): array
{
    return [
        'patientId' => $f['patient']->id,
        'poliId' => (string) $f['poli'],
        'dokterId' => (string) $f['dokter'],
        'jenisLayanan' => 'Rawat Jalan',
        'caraMasuk' => 'Datang Sendiri',
        'penjamin' => 'Umum',
        'jenisPembayaran' => 'Tunai',
        'prioritas' => 'Normal',
        'loketId' => (string) $f['loket']->id,
        'lokasiId' => (string) $f['lokasi'],
        ...$overrides,
    ];
}

function servingTicket(Counter $counter, array $attrs = []): QueueTicket
{
    return QueueTicket::factory()->create([
        'counter_id' => $counter->id,
        'status' => QueueTicketStatus::Serving,
        'called_at' => now(),
        'serving_at' => now(),
        ...$attrs,
    ]);
}

it('menolak tanpa token', function () {
    $this->postJson('/api/visits', [])->assertUnauthorized();
    $this->getJson('/api/registration/options')->assertUnauthorized();
});

it('menolak peran farmasi dan dokter', function (UserRole $role) {
    $f = visitFixture();
    $token = visitToken($role);

    $this->withToken($token)->postJson('/api/visits', visitPayload($f))->assertForbidden();
    $this->withToken($token)->getJson('/api/registration/options')->assertForbidden();
})->with([UserRole::Farmasi, UserRole::Dokter]);

it('opsi memakai nilai yang sama dengan validasi', function () {
    $f = visitFixture();
    Counter::factory()->inactive()->create();

    $res = $this->withToken(visitToken())->getJson('/api/registration/options')->assertOk();

    expect($res->json('caraMasuk'))->toContain('Datang Sendiri')
        ->and($res->json('jenisLayanan'))->toContain('Rawat Jalan')
        ->and($res->json('jenisPembayaran'))->toContain('Tunai')
        // Loket = master Loket aktif (bukan config statis)
        ->and(collect($res->json('loket'))->pluck('id')->all())->toBe([$f['loket']->id])
        // Gedung/Lantai disaring
        ->and(collect($res->json('lokasi'))->pluck('nama')->all())->toBe(['Ruang Periksa 1']);
});

it('mendaftarkan kunjungan dengan nilai dari dropdown', function () {
    $f = visitFixture();
    $ticket = servingTicket($f['loket']);

    $this->withToken(visitToken())
        ->postJson('/api/visits', visitPayload($f, ['tiketId' => (string) $ticket->id]))
        ->assertCreated()
        ->assertJsonPath('poli', 'Poli Umum')
        ->assertJsonPath('dokter', 'dr. Contoh')
        ->assertJsonPath('lokasi', 'Ruang Periksa 1');

    $visit = Visit::query()->sole();
    expect($visit->patient_id)->toBe($f['patient']->id)
        ->and($visit->counter_number)->toBe($f['loket']->id)
        ->and($visit->ticket_id)->toBe((string) $ticket->id);
});

it('menolak kunjungan ganda di poli yang sama pada hari yang sama', function () {
    $f = visitFixture();
    $token = visitToken();

    $this->withToken($token)->postJson('/api/visits', visitPayload($f))->assertCreated();
    $this->withToken($token)->postJson('/api/visits', visitPayload($f))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('poliId');
});

it('menolak tiket yang tidak sedang dilayani di loket ini', function (string $kasus) {
    $f = visitFixture();
    $lain = Counter::factory()->create();

    $ticket = match ($kasus) {
        'masih dipanggil' => servingTicket($f['loket'], ['status' => QueueTicketStatus::Called]),
        'loket lain' => servingTicket($lain),
        'kemarin' => servingTicket($f['loket'], ['queue_date' => today()->subDay()->toDateString()]),
    };

    $this->withToken(visitToken())
        ->postJson('/api/visits', visitPayload($f, ['tiketId' => (string) $ticket->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tiketId');
})->with(['masih dipanggil', 'loket lain', 'kemarin']);

it('menolak pasien tidak aktif, enum asing, dan loket tidak aktif', function () {
    $f = visitFixture(['is_active' => false]);
    $nonaktif = Counter::factory()->inactive()->create();

    $this->withToken(visitToken())
        ->postJson('/api/visits', visitPayload($f, ['caraMasuk' => 'DATANG_SENDIRI', 'loketId' => (string) $nonaktif->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['patientId', 'caraMasuk', 'loketId']);

    expect(Visit::query()->count())->toBe(0);
});

it('menolak pendaftaran bila kuota harian unit sudah penuh (kunjungan batal tidak dihitung)', function () {
    $f = visitFixture();
    $token = visitToken();
    DB::table('polis')->where('id', $f['poli'])->update(['kuota_harian' => 1]);

    $lain = Patient::query()->create([...$f['patient']->only([
        'jenis_identitas', 'tanggal_lahir', 'jenis_kelamin', 'alamat_lengkap', 'province_code', 'regency_code', 'district_code', 'village_code',
    ]), 'nomor_rm' => 'RM00000002', 'nik' => '3201010101000002', 'nama_lengkap' => 'Pasien Kedua', 'nomor_hp' => '081200000002']);

    $this->withToken($token)->postJson('/api/visits', visitPayload($f))->assertCreated();
    $this->withToken($token)->postJson('/api/visits', visitPayload($f, ['patientId' => $lain->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['poliId']);

    Visit::query()->update(['status' => 'Batal']);
    $this->withToken($token)->postJson('/api/visits', visitPayload($f, ['patientId' => $lain->id]))->assertCreated();
});
