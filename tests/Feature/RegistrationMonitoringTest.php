<?php

use App\Enums\QueueTicketStatus;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Counter;
use App\Models\Patient;
use App\Models\QueueTicket;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;

/**
 * Monitoring Pendaftaran & Kunjungan: gabungan tiket antrean, kunjungan, dan jadwal.
 */
function monToken(UserRole $role = UserRole::Perawat): string
{
    $user = User::factory()->role($role)->create(['username' => 'mon_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
}

function monPatient(string $rm, string $nama): Patient
{
    return Patient::query()->create([
        'nomor_rm' => $rm, 'jenis_identitas' => 'NIK', 'nik' => '32010101'.substr($rm, -8), 'nama_lengkap' => $nama,
        'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'Laki-laki', 'alamat_lengkap' => 'Jl. Contoh',
        'province_code' => '32', 'regency_code' => '32.01', 'district_code' => '32.01.01', 'village_code' => '32.01.01.2001',
        'nomor_hp' => '0812'.substr($rm, -8),
    ]);
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 8)->setTime(10, 0));
    $ts = ['created_at' => now(), 'updated_at' => now()];

    $this->poli = DB::table('polis')->insertGetId(['name' => 'Poli Umum', 'kode' => 'PU', 'is_active' => true, ...$ts]);
    $this->dokter = DB::table('doctors')->insertGetId(['name' => 'dr. Monitor', 'poli_id' => $this->poli, 'is_active' => true, ...$ts]);
    $this->lokasi = DB::table('service_locations')->insertGetId(['name' => 'Ruang 1', 'kode' => 'R1', 'tipe' => 'Ruangan', 'is_active' => true, ...$ts]);

    $service = Service::factory()->create(['code' => 'B']);
    $this->loket = Counter::factory()->create();
    $this->loket->services()->attach($service->id);
    $lainnya = Service::factory()->create(['code' => 'F']); // bukan layanan loket pendaftaran

    $mk = fn (string $no, QueueTicketStatus $s, ?Service $svc = null) => QueueTicket::factory()->create([
        'service_id' => ($svc ?? $service)->id, 'ticket_number' => $no, 'status' => $s,
        'issued_at' => now()->setTime(7, (int) substr($no, 1)), 'called_at' => $s === QueueTicketStatus::Waiting ? null : now()->setTime(8, 0),
    ]);
    $this->tiketKunjungan = $mk('B001', QueueTicketStatus::Completed);
    $mk('B002', QueueTicketStatus::Serving);
    $mk('B003', QueueTicketStatus::NoShow);
    $mk('F001', QueueTicketStatus::Waiting, $lainnya);

    $this->budi = monPatient('RM00000201', 'Budi Santoso');
    $this->sari = monPatient('RM00000202', 'Sari Dewi');
    $this->tono = monPatient('RM00000203', 'Tono Batal');

    $this->visit = Visit::query()->create([
        'nomor_kunjungan' => 'KJ20261208-0001', 'patient_id' => $this->budi->id, 'poli_id' => $this->poli,
        'doctor_id' => $this->dokter, 'service_location_id' => $this->lokasi, 'jenis_layanan' => 'Rawat Jalan',
        'cara_masuk' => 'Datang Sendiri', 'penjamin' => 'Umum', 'jenis_pembayaran' => 'Tunai', 'prioritas' => 'Normal',
        'counter_number' => $this->loket->id, 'ticket_id' => (string) $this->tiketKunjungan->id, 'status' => 'Terdaftar',
        'registered_at' => now()->setTime(8, 10), 'visit_date' => '2026-12-08',
    ]);

    $apt = fn (Patient $p, string $status, string $jam, ?int $visitId = null) => Appointment::query()->create([
        'kode' => 'JK-'.$p->id.$jam, 'patient_id' => $p->id, 'poli_id' => $this->poli, 'doctor_id' => $this->dokter,
        'appointment_type' => 'FOLLOWUP', 'status' => $status, 'tanggal' => '2026-12-08', 'jam_mulai' => $jam,
        'jam_selesai' => $jam, 'durasi_menit' => 15, 'visit_id' => $visitId, 'alasan_batal' => $status === 'cancelled' ? 'Minta ganti hari' : null,
    ]);
    $apt($this->budi, 'arrived', '08:00', $this->visit->id);
    $apt($this->sari, 'booked', '13:00');
    $apt($this->tono, 'cancelled', '14:00');
});

it('hanya untuk peran yang boleh melihat data pasien', function () {
    $this->getJson('/api/registration/monitoring')->assertUnauthorized();
    $this->withToken(monToken(UserRole::Farmasi))->getJson('/api/registration/monitoring')->assertForbidden();
});

it('menggabungkan kunjungan, jadwal, dan tiket antrean pendaftaran', function () {
    $res = $this->withToken(monToken())->getJson('/api/registration/monitoring?dari=2026-12-08&sampai=2026-12-08&perPage=50')
        ->assertOk();

    $rows = collect($res->json('data'))->keyBy('id');

    // Kunjungan: nomor antrean asal + jadwal asal, jadwal arrived tidak muncul dua kali
    expect($rows['kunjungan-'.$this->visit->id])
        ->toMatchArray(['status' => 'Menunggu', 'nomorAntrean' => 'B001', 'nomorKunjungan' => 'KJ20261208-0001', 'poli' => 'Poli Umum'])
        ->and($rows['kunjungan-'.$this->visit->id]['jadwal']['jam'])->toBe('08:00')
        ->and($rows->where('sumber', 'jadwal')->pluck('status')->sort()->values()->all())->toBe(['Dibatalkan', 'Terjadwal'])
        // Tiket tanpa kunjungan; B001 sudah jadi kunjungan; F001 bukan layanan pendaftaran
        ->and($rows->where('sumber', 'antrean')->pluck('nomorAntrean')->sort()->values()->all())->toBe(['B002', 'B003'])
        ->and($rows->firstWhere('nomorAntrean', 'B002')['status'])->toBe('Belum Dibuat Kunjungan')
        ->and($rows->firstWhere('nomorAntrean', 'B003')['status'])->toBe('Tidak Hadir');

    expect($res->json('ringkasan'))->toMatchArray([
        'total' => 5, 'Menunggu' => 1, 'Terjadwal' => 1, 'Dibatalkan' => 1, 'Belum Dibuat Kunjungan' => 1, 'Tidak Hadir' => 1,
    ]);

    // Tidak ada NIK / No. HP di respons
    expect(json_encode($res->json()))->not->toContain('3201010100000201')->not->toContain('nik');
});

it('memfilter status, kata kunci, dan halaman', function () {
    $token = monToken();

    $this->withToken($token)->getJson('/api/registration/monitoring?dari=2026-12-08&status=Terjadwal')
        ->assertOk()->assertJsonPath('meta.totalData', 1)->assertJsonPath('data.0.pasien.nama', 'Sari Dewi')
        ->assertJsonPath('ringkasan.total', 5);

    $this->withToken($token)->getJson('/api/registration/monitoring?dari=2026-12-08&q=b002')
        ->assertOk()->assertJsonPath('meta.totalData', 1);

    $this->withToken($token)->getJson('/api/registration/monitoring?dari=2026-12-08&perPage=10&page=9')
        ->assertOk()->assertJsonPath('meta.currentPage', 1);
});

it('menolak rentang tanggal tidak valid', function () {
    $token = monToken();

    $this->withToken($token)->getJson('/api/registration/monitoring?dari=2026-12-08&sampai=2026-12-01')
        ->assertUnprocessable()->assertJsonValidationErrors('sampai');
    $this->withToken($token)->getJson('/api/registration/monitoring?dari=2026-10-01&sampai=2026-12-08')
        ->assertUnprocessable()->assertJsonValidationErrors('sampai');
    $this->withToken($token)->getJson('/api/registration/monitoring?status=Asal')
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});
