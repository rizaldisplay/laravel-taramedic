<?php

use Illuminate\Support\Facades\DB;

/**
 * Jadwal dokter hari ini di layar TV (publik): dari jadwal mingguan SDMK,
 * difilter per unit, tanpa data pribadi tenaga kesehatan.
 * Waktu dibekukan: Selasa 08-12-2026 09:00 WIB.
 */
beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 8)->setTime(9, 0));
    $ts = ['created_at' => now(), 'updated_at' => now()];
    $this->ts = $ts;

    $this->umum = DB::table('polis')->insertGetId(['name' => 'Poli Umum', 'kode' => 'PU', 'is_active' => true, ...$ts]);
    $this->anak = DB::table('polis')->insertGetId(['name' => 'Poli Anak', 'kode' => 'PA', 'is_active' => true, ...$ts]);
    $this->facility = DB::table('facilities')->insertGetId(['name' => 'Klinik', 'is_active' => true, ...$ts]);
});

function scheduleDoctor(int $poli, string $nama, array $days, array $worker = []): int
{
    static $n = 0;
    $n++;
    $ts = test()->ts;

    $workerId = DB::table('health_workers')->insertGetId([
        'sdmk_code' => sprintf('SDMK-%06d', $n), 'nik' => sprintf('32010101019900%02d', $n), 'nama_lengkap' => $nama,
        'gelar_depan' => 'dr.', 'spesialisasi' => 'Dokter Umum',
        'tanggal_lahir' => '1985-01-01', 'jenis_kelamin' => 'Perempuan', 'nomor_hp' => sprintf('0812999900%02d', $n),
        'alamat_lengkap' => 'Jl. Contoh', 'province_code' => '32', 'regency_code' => '32.01',
        'district_code' => '32.01.01', 'village_code' => '32.01.01.2001', 'province_name' => 'Jawa Barat',
        'regency_name' => 'Kab. Bogor', 'district_name' => 'Cibinong', 'village_name' => 'Pakansari',
        'nama_kontak_darurat' => 'Kontak', 'hubungan_kontak_darurat' => 'Saudara', 'nomor_hp_kontak_darurat' => '081299990999',
        'status' => 'Aktif', 'license_status' => 'Aktif', ...$worker, ...$ts,
    ]);
    DB::table('worker_placements')->insert([
        'health_worker_id' => $workerId, 'facility_id' => test()->facility, 'poli_id' => $poli, 'peran' => 'Dokter',
        'status' => 'Aktif', 'tanggal_mulai' => '2026-01-01', ...$ts,
    ]);
    foreach ($days as $hari => [$mulai, $selesai]) {
        DB::table('worker_schedule_days')->insert([
            'health_worker_id' => $workerId, 'hari' => $hari, 'aktif' => true, 'jam_mulai' => $mulai, 'jam_selesai' => $selesai,
            'status' => 'Aktif', ...$ts,
        ]);
    }

    return DB::table('doctors')->insertGetId(['name' => $nama, 'poli_id' => $poli, 'health_worker_id' => $workerId, 'is_active' => true, ...$ts]);
}

it('lists today’s doctor schedule publicly with practice status and no personal data', function () {
    scheduleDoctor($this->umum, 'Sore', ['Selasa' => ['13:00', '17:00']]);
    scheduleDoctor($this->umum, 'Pagi', ['Selasa' => ['08:00', '12:00']]);
    scheduleDoctor($this->anak, 'Subuh', ['Selasa' => ['06:00', '08:30']]);
    scheduleDoctor($this->anak, 'Rabu Saja', ['Rabu' => ['08:00', '12:00']]);

    $res = $this->getJson('/api/queue-display/doctor-schedule')
        ->assertOk()
        ->assertJsonPath('hari', 'Selasa')
        ->assertJsonPath('tanggal', '2026-12-08')
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.nama', 'dr. Subuh')
        ->assertJsonPath('data.0.status', 'selesai')
        ->assertJsonPath('data.1.nama', 'dr. Pagi')
        ->assertJsonPath('data.1.status', 'praktik')
        ->assertJsonPath('data.1.poli', 'Poli Umum')
        ->assertJsonPath('data.1.spesialisasi', 'Dokter Umum')
        ->assertJsonPath('data.2.status', 'akan_praktik');

    expect(array_keys($res->json('data.0')))->not->toContain('nik')->not->toContain('nomorHp')->not->toContain('foto');
    expect($res->getContent())->not->toContain('3201010101')->not->toContain('08129999');
});

it('filters the schedule per unit and skips doctors who are inactive or not placed', function () {
    scheduleDoctor($this->umum, 'Umum', ['Selasa' => ['08:00', '12:00']]);
    scheduleDoctor($this->anak, 'Anak', ['Selasa' => ['08:00', '12:00']]);
    scheduleDoctor($this->anak, 'Cuti', ['Selasa' => ['08:00', '12:00']], ['status' => 'Tidak Aktif']);
    $nonaktif = scheduleDoctor($this->anak, 'Nonaktif', ['Selasa' => ['08:00', '12:00']]);
    DB::table('doctors')->where('id', $nonaktif)->update(['is_active' => false]);

    $this->getJson('/api/queue-display/doctor-schedule?unit=poli-'.$this->anak)
        ->assertOk()
        ->assertJsonPath('unitId', 'poli-'.$this->anak)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.nama', 'dr. Anak');

    // Unit tidak dikenal -> semua unit
    $this->getJson('/api/queue-display/doctor-schedule?unit=poli-999')
        ->assertOk()
        ->assertJsonPath('unitId', 'all')
        ->assertJsonCount(2, 'data');
});
