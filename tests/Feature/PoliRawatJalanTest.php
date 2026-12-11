<?php

use App\Enums\UserRole;
use App\Events\QueueDisplayUpdated;
use App\Models\Patient;
use App\Models\QueueTicket;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitCall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Poli Rawat Jalan: worklist, panggil ke ruang (diumumkan ke TV unit), alur
 * status FHIR Encounter. Waktu dibekukan Selasa 08-12-2026 09:00.
 */
beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 8)->setTime(9, 0));
    config(['doctors.allow_unlinked' => true, 'broadcasting.default' => 'log']);
    $ts = ['created_at' => now(), 'updated_at' => now()];

    $this->poli = DB::table('polis')->insertGetId(['name' => 'Poli Umum', 'kode' => 'POLI-1', 'is_active' => true, ...$ts]);
    $this->poliLain = DB::table('polis')->insertGetId(['name' => 'Poli Gigi', 'kode' => 'POLI-3', 'is_active' => true, ...$ts]);
    $this->dokter = DB::table('doctors')->insertGetId(['name' => 'dr. Umum', 'poli_id' => $this->poli, 'is_active' => true, ...$ts]);
    $this->ruang = DB::table('service_locations')->insertGetId(['name' => 'Ruang Poli Umum', 'kode' => 'RPU', 'tipe' => 'Ruang', 'poli_id' => $this->poli, 'is_active' => true, ...$ts]);
    $this->ruangGigi = DB::table('service_locations')->insertGetId(['name' => 'Ruang Gigi', 'kode' => 'RG', 'tipe' => 'Ruang', 'poli_id' => $this->poliLain, 'is_active' => true, ...$ts]);
});

function poliToken(UserRole $role = UserRole::Perawat): string
{
    $user = User::factory()->role($role)->create(['username' => 'poli_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
}

/** Kunjungan dari tiket loket (B00n), kecuali `tiket: false` (didaftarkan langsung). */
function poliVisit(string $nama, array $attrs = [], bool $tiket = true): Visit
{
    static $n = 0;
    $n++;
    $ticket = $tiket ? QueueTicket::factory()->create(['ticket_number' => sprintf('B%03d', $n), 'sequence' => $n]) : null;
    $patient = Patient::query()->create([
        'nomor_rm' => sprintf('RM%08d', 500 + $n), 'jenis_identitas' => 'NIK', 'nik' => sprintf('32010101010005%02d', $n),
        'nama_lengkap' => $nama, 'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'Perempuan', 'alamat_lengkap' => 'Jl. Contoh',
        'province_code' => '32', 'regency_code' => '32.01', 'district_code' => '32.01.01', 'village_code' => '32.01.01.2001',
        'nomor_hp' => sprintf('0812000005%02d', $n),
    ]);

    $visit = Visit::query()->create([
        'nomor_kunjungan' => sprintf('KJ20261208-%04d', $n), 'patient_id' => $patient->id, 'poli_id' => test()->poli,
        'doctor_id' => test()->dokter, 'service_location_id' => test()->ruang, 'jenis_layanan' => 'Rawat Jalan',
        'cara_masuk' => 'Datang Sendiri', 'penjamin' => 'Umum', 'jenis_pembayaran' => 'Tunai', 'prioritas' => 'Normal',
        'counter_number' => 1, 'ticket_id' => $ticket ? (string) $ticket->id : null, 'status' => 'Terdaftar', 'registered_at' => now()->subMinutes(60 - $n), 'visit_date' => now()->toDateString(),
        ...$attrs,
    ]);

    return $visit->refresh();
}

it('membatasi akses worklist: tanpa token 401, farmasi 403', function () {
    $this->getJson('/api/poli-rawat-jalan?poliId='.$this->poli)->assertUnauthorized();

    $token = poliToken(UserRole::Farmasi);
    $this->withToken($token)->getJson('/api/poli-rawat-jalan?poliId='.$this->poli)->assertForbidden();
    $this->withToken($token)->postJson('/api/poli-rawat-jalan/call-next', ['poliId' => $this->poli])->assertForbidden();
});

it('memakai nomor tiket antrean loket yang sama, tanpa membuat nomor baru', function () {
    $tiket = poliVisit('Dari Kiosk');
    $langsung = poliVisit('Daftar Langsung', tiket: false);

    expect($tiket->nomorAntrean())->toBe($tiket->ticket->ticket_number)
        ->and($tiket->nomorAntrean())->toStartWith('B')
        ->and($tiket->nomor_antrean_poli)->toBeNull()
        ->and($langsung->nomorAntrean())->toBe($langsung->nomor_kunjungan);

    $token = poliToken();
    $this->withToken($token)->getJson('/api/poli-rawat-jalan?poliId='.$this->poli.'&q='.$tiket->nomorAntrean())
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.nomorAntrean', $tiket->nomorAntrean());
    $this->withToken($token)->getJson('/api/poli-rawat-jalan?poliId='.$this->poli)
        ->assertOk()->assertJsonFragment(['nomorAntrean' => $langsung->nomor_kunjungan]);
});

it('menampilkan worklist urut prioritas dengan ringkasan, tanpa NIK/No. HP', function () {
    poliVisit('Normal Awal');
    poliVisit('Darurat', ['prioritas' => 'Darurat']);
    poliVisit('Selesai', ['status' => 'Selesai']);

    $res = $this->withToken(poliToken(UserRole::Dokter))->getJson('/api/poli-rawat-jalan?poliId='.$this->poli)
        ->assertOk()
        ->assertJsonPath('data.0.pasien.nama', 'Darurat')
        ->assertJsonPath('data.0.statusFhir', 'arrived')
        ->assertJsonPath('data.0.bisaDipanggil', true)
        ->assertJsonPath('data.0.pasien.jenisKelamin', 'P')
        ->assertJsonPath('data.0.pasien.usia', '36 th')
        ->assertJsonPath('ringkasan.total', 3)
        ->assertJsonPath('ringkasan.menunggu', 2)
        ->assertJsonPath('ringkasan.selesai', 1);

    expect($res->getContent())->not->toContain('3201010101000')->not->toContain('08120000');

    $this->withToken(poliToken())->getJson('/api/poli-rawat-jalan?poliId='.$this->poli.'&status=antre&q=awal')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.pasien.nama', 'Normal Awal');
});

it('memanggil pasien berikutnya dan mengumumkannya ke layar TV unit poli tanpa nama pasien', function () {
    Event::fake([QueueDisplayUpdated::class]);
    poliVisit('Normal Awal');
    $darurat = poliVisit('Darurat Rahasia', ['prioritas' => 'Darurat']);

    $this->withToken(poliToken())->postJson('/api/poli-rawat-jalan/call-next', ['poliId' => $this->poli])
        ->assertOk()
        ->assertJsonPath('data.id', $darurat->id)
        ->assertJsonPath('data.status', 'Dipanggil')
        ->assertJsonPath('data.jumlahPanggil', 1);

    $call = VisitCall::query()->sole();
    Event::assertDispatched(QueueDisplayUpdated::class, function (QueueDisplayUpdated $e) use ($call, $darurat) {
        $a = $e->announcement;

        return $a['ticket_number'] === $darurat->nomorAntrean()
            && $a['call_id'] === VisitCall::CALL_ID_OFFSET + $call->id
            && $a['unit_id'] === 'poli-'.$this->poli
            && $a['counter_name'] === 'Ruang Poli Umum'
            && $a['message'] === 'Nomor antrian '.$darurat->nomorAntrean().', silakan menuju Ruang Poli Umum.'
            && ! str_contains(json_encode($a), 'Rahasia');
    });

    // Layar TV yang baru dibuka langsung menampilkan panggilan poli ini.
    $this->getJson('/api/queue-display/board?unit=poli-'.$this->poli)
        ->assertOk()->assertJsonPath('data.current.ticket_number', $darurat->nomorAntrean())
        ->assertJsonPath('data.current.counter_name', 'Ruang Poli Umum');
});

it('menolak panggilan baru selama masih ada pasien dipanggil di dokter yang sama', function () {
    Event::fake([QueueDisplayUpdated::class]);
    $token = poliToken();
    $a = poliVisit('Pasien A');
    poliVisit('Pasien B');

    $this->withToken($token)->postJson('/api/poli-rawat-jalan/call-next', ['poliId' => $this->poli])->assertOk();
    $this->withToken($token)->postJson('/api/poli-rawat-jalan/call-next', ['poliId' => $this->poli])
        ->assertUnprocessable()->assertJsonValidationErrors('status');

    // Panggil ulang pasien yang sama boleh
    $this->withToken($token)->postJson("/api/poli-rawat-jalan/{$a->id}/call")->assertOk()->assertJsonPath('data.jumlahPanggil', 2);

    $this->withToken($token)->patchJson("/api/poli-rawat-jalan/{$a->id}/status", ['status' => 'Dilayani'])->assertOk();
    $this->withToken($token)->postJson('/api/poli-rawat-jalan/call-next', ['poliId' => $this->poli])
        ->assertOk()->assertJsonPath('data.pasien.nama', 'Pasien B');

    // Ruang milik poli lain ditolak
    $this->withToken($token)->postJson("/api/poli-rawat-jalan/{$a->id}/call", ['lokasiId' => $this->ruangGigi])
        ->assertUnprocessable();

    // Antrean habis
    $this->withToken($token)->patchJson('/api/poli-rawat-jalan/'.Visit::query()->where('status', 'Dipanggil')->value('id').'/status', ['status' => 'Dilewati'])->assertOk();
    $this->withToken($token)->postJson('/api/poli-rawat-jalan/call-next', ['poliId' => $this->poli])
        ->assertUnprocessable()->assertJsonPath('message', 'Tidak ada pasien menunggu di poli ini.');
});

it('mengikuti alur status pelayanan dan menuntaskan jadwal kunjungan', function () {
    Event::fake([QueueDisplayUpdated::class]);
    $token = poliToken(UserRole::Dokter);
    $v = poliVisit('Pasien Alur');
    $apt = DB::table('appointments')->insertGetId([
        'kode' => 'JK-1', 'patient_id' => $v->patient_id, 'poli_id' => $this->poli, 'doctor_id' => $this->dokter,
        'appointment_type' => 'ROUTINE', 'status' => 'arrived', 'tanggal' => '2026-12-08', 'jam_mulai' => '08:00', 'jam_selesai' => '08:15',
        'durasi_menit' => 15, 'visit_id' => $v->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Terdaftar tidak bisa langsung selesai / dilayani
    $this->withToken($token)->patchJson("/api/poli-rawat-jalan/{$v->id}/status", ['status' => 'Selesai'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');

    $this->withToken($token)->postJson("/api/poli-rawat-jalan/{$v->id}/call")->assertOk();
    $this->travel(5)->minutes();
    $this->withToken($token)->patchJson("/api/poli-rawat-jalan/{$v->id}/status", ['status' => 'Dilayani'])
        ->assertOk()->assertJsonPath('data.statusFhir', 'in-progress')->assertJsonPath('data.waktuMulai', '09:05');
    $this->withToken($token)->patchJson("/api/poli-rawat-jalan/{$v->id}/status", ['status' => 'Selesai'])
        ->assertOk()->assertJsonPath('data.statusFhir', 'finished')->assertJsonPath('data.statusBerikutnya', []);

    expect(DB::table('appointments')->where('id', $apt)->value('status'))->toBe('fulfilled');
    $this->withToken($token)->postJson("/api/poli-rawat-jalan/{$v->id}/call")->assertUnprocessable();
});

it('mewajibkan alasan saat membatalkan kunjungan', function () {
    $token = poliToken();
    $v = poliVisit('Pasien Batal');

    $this->withToken($token)->patchJson("/api/poli-rawat-jalan/{$v->id}/status", ['status' => 'Batal'])
        ->assertUnprocessable()->assertJsonValidationErrors('alasan');
    $this->withToken($token)->patchJson("/api/poli-rawat-jalan/{$v->id}/status", ['status' => 'Batal', 'alasan' => 'Pasien pulang'])
        ->assertOk()->assertJsonPath('data.status', 'Batal')->assertJsonPath('data.alasanBatal', 'Pasien pulang');
});

it('menyediakan opsi poli beserta ruang dan dokter', function () {
    $this->withToken(poliToken())->getJson('/api/poli-rawat-jalan/options')
        ->assertOk()
        ->assertJsonPath('data.1.nama', 'Poli Umum')
        ->assertJsonPath('data.1.ruang.0.nama', 'Ruang Poli Umum')
        ->assertJsonPath('data.1.dokter.0.nama', 'dr. Umum');
});
