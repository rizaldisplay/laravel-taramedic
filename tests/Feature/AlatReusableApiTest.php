<?php

use App\Enums\UserRole;
use App\Models\MedicalAsset;
use App\Models\MedicalAssetEvent;
use App\Models\User;

/**
 * Alat Reusable (/api/alat-reusable/*): otorisasi, registrasi (kode otomatis, unik tanpa peka huruf), ubah data,
 * event lifecycle (lokasi/status hanya lewat event, aturan mutasi/perubahan status/kalibrasi), ringkasan & filter.
 */
function alatUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function alatAs(User $user)
{
    static $tokens = [];
    $kunci = $user->id.'|'.$user->password;
    $reset = function () {
        app()->forgetInstance('tymon.jwt');
        app()->forgetInstance('tymon.jwt.auth');
        app('auth')->forgetGuards();
    };
    $reset();
    $tokens[$kunci] ??= test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
    $reset();

    return test()->withToken($tokens[$kunci]);
}

beforeEach(function () {
    $this->farmasi = alatUser(UserRole::Farmasi, 'farmasi_alat');
    $this->perawat = alatUser(UserRole::Perawat, 'perawat_alat');
    $this->body = fn (array $o = []) => [
        'namaAlat' => 'Set Bedah Minor', 'nomorSerial' => 'SN-001', 'merkModel' => 'Aesculap', 'lokasi' => 'Poli Umum',
        'status' => 'tersedia', ...$o,
    ];
});

it('membatasi akses per peran', function () {
    $this->getJson('/api/alat-reusable')->assertUnauthorized();
    alatAs(alatUser(UserRole::Kasir, 'kasir_alat'))->getJson('/api/alat-reusable')->assertForbidden();

    alatAs($this->perawat)->getJson('/api/alat-reusable')->assertOk()
        ->assertJsonPath('bisaKelola', false)->assertJsonPath('bisaCatatEvent', true);
    alatAs($this->perawat)->postJson('/api/alat-reusable', ($this->body)())->assertForbidden();

    $id = alatAs($this->farmasi)->postJson('/api/alat-reusable', ($this->body)())->assertCreated()->json('id');
    alatAs($this->perawat)->putJson("/api/alat-reusable/{$id}", ['kodeAset' => 'AST-0001', 'namaAlat' => 'X'])->assertForbidden();
    alatAs($this->perawat)->postJson("/api/alat-reusable/{$id}/event", ['jenis' => 'sterilisasi', 'lokasi' => 'CSSD', 'status' => 'sterilisasi'])->assertOk();
});

it('mendaftarkan alat dengan kode otomatis dan menolak duplikat', function () {
    $api = fn () => alatAs($this->farmasi);
    $api()->postJson('/api/alat-reusable', [])->assertUnprocessable()->assertJsonValidationErrors(['namaAlat', 'lokasi', 'status']);

    $res = $api()->postJson('/api/alat-reusable', ($this->body)(['catatan' => 'Lengkap 12 instrumen']))->assertCreated()
        ->assertJsonPath('kodeAset', 'AST-0001')->assertJsonPath('statusLabel', 'Tersedia')->assertJsonPath('jumlahEvent', 1);
    $api()->postJson('/api/alat-reusable', ($this->body)(['nomorSerial' => 'sn-001']))->assertUnprocessable()->assertJsonValidationErrors(['nomorSerial']);
    $api()->postJson('/api/alat-reusable', ($this->body)(['kodeAset' => 'ast-0001', 'nomorSerial' => null]))->assertUnprocessable()->assertJsonValidationErrors(['kode']);

    // Kode manual dipakai apa adanya (huruf besar); kode otomatis melewati yang sudah dipakai.
    $api()->postJson('/api/alat-reusable', ($this->body)(['kodeAset' => 'ast-0002', 'nomorSerial' => 'SN-002']))->assertCreated()->assertJsonPath('kodeAset', 'AST-0002');
    $api()->postJson('/api/alat-reusable', ($this->body)(['nomorSerial' => null, 'namaAlat' => 'Stetoskop']))->assertCreated()->assertJsonPath('kodeAset', 'AST-0003');

    $detail = $api()->getJson("/api/alat-reusable/{$res->json('id')}")->assertOk();
    expect($detail->json('historiEvent.0.jenis'))->toBe('registrasi')
        ->and($detail->json('historiEvent.0.keterangan'))->toBe('Lengkap 12 instrumen')
        ->and($detail->json('historiEvent.0.petugas'))->toBe('Farmasi_alat');
});

it('mencatat event lifecycle sesuai aturan', function () {
    $id = alatAs($this->farmasi)->postJson('/api/alat-reusable', ($this->body)())->assertCreated()->json('id');
    $api = fn () => alatAs($this->perawat);

    $api()->postJson("/api/alat-reusable/{$id}/event", ['jenis' => 'registrasi', 'lokasi' => 'X', 'status' => 'tersedia'])
        ->assertUnprocessable()->assertJsonValidationErrors(['jenis']);
    $api()->postJson("/api/alat-reusable/{$id}/event", ['jenis' => 'mutasi_lokasi', 'lokasi' => 'poli umum', 'status' => 'tersedia'])
        ->assertUnprocessable()->assertJsonValidationErrors(['lokasi']);
    $api()->postJson("/api/alat-reusable/{$id}/event", ['jenis' => 'perubahan_status', 'lokasi' => 'Poli Umum', 'status' => 'tersedia'])
        ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $api()->postJson("/api/alat-reusable/{$id}/event", ['jenis' => 'sterilisasi', 'lokasi' => 'CSSD', 'status' => 'sterilisasi', 'kalibrasiBerikutnya' => now()->addMonth()->format('Y-m-d')])
        ->assertUnprocessable()->assertJsonValidationErrors(['kalibrasiBerikutnya']);
    $api()->postJson("/api/alat-reusable/{$id}/event", ['jenis' => 'kalibrasi', 'lokasi' => 'Vendor', 'status' => 'kalibrasi', 'kalibrasiBerikutnya' => now()->format('Y-m-d')])
        ->assertUnprocessable()->assertJsonValidationErrors(['kalibrasiBerikutnya']);

    $api()->postJson("/api/alat-reusable/{$id}/event", ['jenis' => 'mutasi_lokasi', 'lokasi' => 'UGD', 'status' => 'digunakan', 'keterangan' => 'Dipinjam UGD'])
        ->assertOk()->assertJsonPath('lokasi', 'UGD')->assertJsonPath('status', 'digunakan')
        ->assertJsonPath('historiEvent.0.lokasiSebelum', 'Poli Umum')->assertJsonPath('historiEvent.0.statusSebelum', 'tersedia');
    $jadwal = now()->addYear()->format('Y-m-d');
    $api()->postJson("/api/alat-reusable/{$id}/event", ['jenis' => 'kalibrasi', 'lokasi' => 'UGD', 'status' => 'tersedia', 'kalibrasiBerikutnya' => $jadwal])
        ->assertOk()->assertJsonPath('kalibrasiBerikutnya', $jadwal)->assertJsonPath('jumlahEvent', 3);

    // Lokasi & status tidak bisa diubah lewat ubah data.
    alatAs($this->farmasi)->putJson("/api/alat-reusable/{$id}", ['kodeAset' => 'AST-0001', 'namaAlat' => 'Set Bedah Minor', 'lokasi' => 'Gudang', 'status' => 'rusak'])
        ->assertUnprocessable()->assertJsonValidationErrors(['lokasi', 'status']);
});

it('mengubah data identitas dengan riwayat dan tanpa event bila tidak berubah', function () {
    $id = alatAs($this->farmasi)->postJson('/api/alat-reusable', ($this->body)())->assertCreated()->json('id');
    $isi = ['kodeAset' => 'AST-0001', 'namaAlat' => 'Set Bedah Minor', 'nomorSerial' => 'SN-001', 'merkModel' => 'Aesculap'];

    alatAs($this->farmasi)->putJson("/api/alat-reusable/{$id}", $isi)->assertOk()->assertJsonPath('jumlahEvent', 1);
    alatAs($this->farmasi)->putJson("/api/alat-reusable/{$id}", [...$isi, 'namaAlat' => 'Set Bedah Minor 12 pcs', 'merkModel' => null])
        ->assertOk()->assertJsonPath('namaAlat', 'Set Bedah Minor 12 pcs')->assertJsonPath('jumlahEvent', 2)
        ->assertJsonPath('historiEvent.0.jenis', 'ubah_data')->assertJsonPath('historiEvent.0.keterangan', 'Diubah: nama, merk/model.');
    expect(MedicalAssetEvent::count())->toBe(2);
});

it('meringkas status, kalibrasi jatuh tempo, dan menyaring daftar', function () {
    $api = fn () => alatAs($this->farmasi);
    $api()->postJson('/api/alat-reusable', ($this->body)(['kalibrasiBerikutnya' => now()->addDays(10)->format('Y-m-d')]))->assertCreated();
    $api()->postJson('/api/alat-reusable', ($this->body)(['namaAlat' => 'Tensimeter', 'nomorSerial' => 'SN-T', 'kalibrasiBerikutnya' => now()->subDay()->format('Y-m-d')]))->assertCreated();
    $api()->postJson('/api/alat-reusable', ($this->body)(['namaAlat' => 'Nebulizer', 'nomorSerial' => 'SN-N', 'status' => 'rusak', 'kalibrasiBerikutnya' => now()->subDay()->format('Y-m-d')]))->assertCreated();
    $api()->postJson('/api/alat-reusable', ($this->body)(['namaAlat' => 'Otoskop', 'nomorSerial' => 'SN-O', 'lokasi' => 'Poli Anak']))->assertCreated();

    $res = $api()->getJson('/api/alat-reusable')->assertOk()
        ->assertJsonPath('ringkasan.total', 4)->assertJsonPath('ringkasan.tersedia', 3)->assertJsonPath('ringkasan.rusak', 1)
        ->assertJsonPath('ringkasan.kalibrasiJatuhTempo', 2)->assertJsonPath('ringkasan.kalibrasiLewat', 1);
    expect($res->json('opsi.lokasi'))->toBe(['Poli Anak', 'Poli Umum'])->and($res->json('opsi.jenisEvent'))->toHaveCount(5);

    $api()->getJson('/api/alat-reusable?kalibrasi=jatuh_tempo')->assertJsonCount(2, 'data');
    $api()->getJson('/api/alat-reusable?status=rusak')->assertJsonCount(1, 'data')->assertJsonPath('data.0.namaAlat', 'Nebulizer');
    $api()->getJson('/api/alat-reusable?search=sn-t')->assertJsonCount(1, 'data')->assertJsonPath('data.0.kalibrasiLewat', true);
    expect(MedicalAsset::count())->toBe(4);
});
