<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\SdmkReference;
use App\Models\User;

/**
 * Manajemen Klinik > SDMK > Divisi & Jabatan (/api/divisi-jabatan/{divisi|jabatan}): otorisasi, kode otomatis,
 * keunikan, aturan status divisi-jabatan, pencarian, impor/ekspor, dan pilihan jabatan di formulir SDMK.
 */
function djToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $user = User::factory()->role($role)->create(['username' => 'dj_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

it('membolehkan semua akun aktif membaca tetapi hanya pengelola yang mengubah', function () {
    $this->getJson('/api/divisi-jabatan/divisi')->assertUnauthorized();
    $d = SdmkReference::create(['type' => 'divisi', 'value' => 'farmasi', 'label' => 'Farmasi', 'code' => 'FARMASI']);

    $token = djToken(UserRole::Perawat);
    $this->withToken($token)->getJson('/api/divisi-jabatan/divisi')->assertOk()->assertJsonPath('bisaKelola', false)->assertJsonPath('data.0.kode', 'FARMASI');
    $this->withToken($token)->getJson('/api/divisi-jabatan/lain')->assertNotFound();
    $this->withToken($token)->postJson('/api/divisi-jabatan/divisi', ['nama' => 'TI'])->assertForbidden();
    $this->withToken($token)->putJson("/api/divisi-jabatan/divisi/{$d->id}", ['kode' => 'FRM', 'nama' => 'X'])->assertForbidden();
    $this->withToken($token)->putJson("/api/divisi-jabatan/divisi/{$d->id}/status", ['status' => 'nonaktif'])->assertForbidden();
    $this->withToken($token)->postJson('/api/divisi-jabatan/divisi/impor', ['rows' => [['nama_divisi' => 'X']]])->assertForbidden();
});

it('membuat divisi dan jabatan dengan kode otomatis, menolak duplikat, dan mencatat audit', function () {
    $token = djToken();

    $this->withToken($token)->postJson('/api/divisi-jabatan/divisi', ['nama' => ''])->assertUnprocessable()->assertJsonValidationErrors(['nama']);
    $div = $this->withToken($token)->postJson('/api/divisi-jabatan/divisi', ['nama' => 'Teknologi Informasi', 'keterangan' => 'Sistem klinik'])
        ->assertCreated()->assertJsonPath('kode', 'TEKNOLOGI-INFORMASI')->assertJsonPath('status', 'aktif')->json();
    $this->withToken($token)->postJson('/api/divisi-jabatan/divisi', ['nama' => 'teknologi informasi'])
        ->assertUnprocessable()->assertJsonValidationErrors(['nama']);
    $this->withToken($token)->postJson('/api/divisi-jabatan/divisi', ['nama' => 'TI Cabang', 'kode' => 'teknologi-informasi'])
        ->assertUnprocessable()->assertJsonValidationErrors(['kode']);

    $this->withToken($token)->postJson('/api/divisi-jabatan/jabatan', ['nama' => 'Staf IT'])->assertUnprocessable()->assertJsonValidationErrors(['divisiId']);
    $jab = $this->withToken($token)->postJson('/api/divisi-jabatan/jabatan', ['nama' => 'Staf IT', 'divisiId' => $div['id']])
        ->assertCreated()->assertJsonPath('kode', 'STAF-IT')->assertJsonPath('namaDivisi', 'Teknologi Informasi')->json();

    // Ubah nama divisi: jabatan ikut menampilkan nama baru, value tetap.
    $this->withToken($token)->putJson("/api/divisi-jabatan/divisi/{$div['id']}", ['kode' => 'TI', 'nama' => 'TI dan Umum'])
        ->assertOk()->assertJsonPath('kode', 'TI');
    $this->withToken($token)->getJson('/api/divisi-jabatan/jabatan?search=umum')->assertOk()
        ->assertJsonPath('data.0.id', $jab['id'])->assertJsonPath('data.0.namaDivisi', 'TI dan Umum');
    expect(SdmkReference::find($div['id'])->value)->toBe('teknologi_informasi');
    expect(AuditLog::whereIn('action', ['divisi.create', 'divisi.update', 'jabatan.create'])->count())->toBe(3);
});

it('menolak menonaktifkan divisi yang masih punya jabatan aktif dan mengaktifkan jabatan di divisi nonaktif', function () {
    $token = djToken();
    $div = SdmkReference::create(['type' => 'divisi', 'value' => 'gizi', 'label' => 'Gizi', 'code' => 'GIZI']);
    $jab = SdmkReference::create(['type' => 'jabatan', 'value' => 'ahli_gizi', 'label' => 'Ahli Gizi', 'code' => 'AHLI-GIZI', 'parent_value' => 'gizi']);

    $this->withToken($token)->putJson("/api/divisi-jabatan/divisi/{$div->id}/status", ['status' => 'nonaktif'])
        ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $this->withToken($token)->putJson("/api/divisi-jabatan/jabatan/{$jab->id}/status", ['status' => 'nonaktif'])
        ->assertOk()->assertJsonPath('status', 'nonaktif')->assertJsonPath('jumlahPenempatan', 0);
    $this->withToken($token)->putJson("/api/divisi-jabatan/divisi/{$div->id}/status", ['status' => 'nonaktif'])->assertOk();
    $this->withToken($token)->putJson("/api/divisi-jabatan/jabatan/{$jab->id}/status", ['status' => 'aktif'])
        ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    // Divisi nonaktif tidak bisa dipilih untuk jabatan baru; id divisi tidak bisa dipakai sebagai jabatan.
    $this->withToken($token)->postJson('/api/divisi-jabatan/jabatan', ['nama' => 'Nutrisionis', 'divisiId' => $div->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['divisiId']);
    $this->withToken($token)->putJson("/api/divisi-jabatan/jabatan/{$div->id}/status", ['status' => 'aktif'])->assertNotFound();
});

it('menampilkan jabatan lama tanpa kode dengan kode turunan dan memfilter per divisi & status', function () {
    $token = djToken(UserRole::AdminSistem);
    SdmkReference::create(['type' => 'jabatan', 'value' => 'kepala_unit', 'label' => 'Kepala Unit']);
    $div = SdmkReference::create(['type' => 'divisi', 'value' => 'lab', 'label' => 'Laboratorium', 'code' => 'LAB']);
    SdmkReference::create(['type' => 'jabatan', 'value' => 'atlm', 'label' => 'ATLM', 'code' => 'ATLM', 'parent_value' => 'lab', 'is_active' => false]);

    $this->withToken($token)->getJson('/api/divisi-jabatan/jabatan?search=kepala-unit')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.kode', 'KEPALA-UNIT')->assertJsonPath('data.0.divisiId', '');
    $this->withToken($token)->getJson("/api/divisi-jabatan/jabatan?divisiId={$div->id}&status=nonaktif")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.kode', 'ATLM')
        ->assertJsonPath('ringkasan.jabatan', ['aktif' => 1, 'total' => 2]);
});

it('mengimpor per kode tanpa menimpa sel kosong, melaporkan baris gagal, dan mengekspor CSV', function () {
    $token = djToken();
    SdmkReference::create(['type' => 'divisi', 'value' => 'farmasi', 'label' => 'Farmasi', 'code' => 'FARMASI', 'description' => 'Obat']);

    $this->withToken($token)->postJson('/api/divisi-jabatan/divisi/impor', ['rows' => [
        ['baris' => 2, 'kode' => 'FARMASI', 'nama_divisi' => 'Farmasi Klinik'],
        ['baris' => 3, 'kode' => 'KASIR', 'nama_divisi' => 'Kasir', 'status' => 'nonaktif'],
        ['baris' => 4, 'kode' => 'x', 'nama_divisi' => 'Salah'],
    ]])->assertOk()->assertJsonPath('data.dibuat', 1)->assertJsonPath('data.diperbarui', 1)->assertJsonPath('data.gagal.0.baris', 4);
    $farmasi = SdmkReference::where('type', 'divisi')->where('code', 'FARMASI')->first();
    expect($farmasi->label)->toBe('Farmasi Klinik')->and($farmasi->description)->toBe('Obat');
    expect(SdmkReference::where('code', 'KASIR')->value('is_active'))->toBeFalse();

    $this->withToken($token)->postJson('/api/divisi-jabatan/jabatan/impor', ['rows' => [
        ['kode' => 'APOTEKER', 'kode_divisi' => 'FARMASI', 'nama_jabatan' => 'Apoteker'],
        ['kode' => 'TTK', 'nama_divisi' => 'Tidak Ada', 'nama_jabatan' => 'TTK'],
    ]])->assertOk()->assertJsonPath('data.dibuat', 1)->assertJsonPath('data.gagal.0.kode', 'TTK');

    $csv = $this->withToken($token)->get('/api/divisi-jabatan/jabatan/ekspor')->assertOk()->streamedContent();
    expect($csv)->toContain('kode,kode_divisi,nama_divisi,nama_jabatan,keterangan,status')->toContain('APOTEKER,FARMASI,"Farmasi Klinik",Apoteker,,aktif');
});

it('hanya menawarkan jabatan aktif di formulir SDMK beserta nama divisinya', function () {
    $token = djToken();
    SdmkReference::create(['type' => 'divisi', 'value' => 'farmasi', 'label' => 'Farmasi', 'code' => 'FARMASI']);
    SdmkReference::create(['type' => 'jabatan', 'value' => 'apoteker', 'label' => 'Apoteker', 'parent_value' => 'farmasi']);
    SdmkReference::create(['type' => 'jabatan', 'value' => 'lama', 'label' => 'Lama', 'is_active' => false]);

    $this->withToken($token)->getJson('/api/sdmk/options')->assertOk()
        ->assertJsonPath('jabatan', [['value' => 'apoteker', 'label' => 'Apoteker', 'divisi' => 'Farmasi']]);
});
