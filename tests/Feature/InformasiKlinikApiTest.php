<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ClinicDisplayInfo;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Manajemen Klinik > Informasi Klinik (/api/informasi-klinik): identitas klinik (key settings NAVA),
 * teks berjalan, dan informasi layar antrean + ringkasan publik.
 */
function ikToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $user = User::factory()->role($role)->create(['username' => 'ik_'.$role->value, 'email' => 'ik_'.$role->value.'@klinik.test', 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function ikProfil(array $o = []): array
{
    return [...[
        'namaKlinik' => 'Klinik Pratama Sehat',
        'slogan' => 'Sehat bersama',
        'alamatKlinik' => 'Jl. Contoh No. 1, Cirebon',
        'nomorTelepon' => '0815 1121 0060',
        'email' => 'info@klinik.test',
        'situsWeb' => 'www.klinik.test',
        'catatanTiketAntrean' => 'Simpan tiket ini.',
    ], ...$o];
}

beforeEach(fn () => Storage::fake('public'));

it('menolak tanpa token, peran yang tidak berhak, dan publik tidak butuh token', function () {
    $this->getJson('/api/informasi-klinik')->assertUnauthorized();
    $this->postJson('/api/informasi-klinik/informasi', [])->assertUnauthorized();

    $token = ikToken(UserRole::Dokter);
    $this->withToken($token)->getJson('/api/informasi-klinik')->assertForbidden();
    $this->withToken($token)->putJson('/api/informasi-klinik/teks-berjalan', ['aktif' => true, 'kecepatan' => 'normal', 'jedaMs' => 1000])->assertForbidden();

    $this->getJson('/api/informasi-klinik/publik')->assertOk()->assertJsonStructure(['data' => ['klinik' => ['nama', 'logoUrl'], 'teksBerjalan', 'jamOperasional', 'reservasiLayanan']]);
});

it('menyimpan profil klinik ke key settings NAVA, logo, dan mencatat audit', function () {
    $token = ikToken();

    $this->withToken($token)->post('/api/informasi-klinik/profil', ikProfil(['logo' => UploadedFile::fake()->image('logo.png', 120, 80)]), ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.namaKlinik', 'Klinik Pratama Sehat')
        ->assertJsonPath('data.situsWeb', 'https://www.klinik.test')
        ->assertJsonPath('data.catatanTiketAntrean', 'Simpan tiket ini.');

    $settings = app(SettingsService::class);
    expect($settings->institutionName())->toBe('Klinik Pratama Sehat')
        ->and($settings->getString('institution_address'))->toBe('Jl. Contoh No. 1, Cirebon')
        ->and($settings->institutionLogoUrl())->not->toBeNull();
    $path = $settings->institutionLogoAsset()->path;
    Storage::disk('public')->assertExists($path);

    // Hapus logo: berkas dibuang.
    $this->withToken($token)->post('/api/informasi-klinik/profil', ikProfil(['hapusLogo' => '1']), ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.logoUrl', null);
    Storage::disk('public')->assertMissing($path);

    expect(AuditLog::where('action', 'clinic_info.profile.update')->count())->toBe(2);

    $this->withToken($token)->getJson('/api/informasi-klinik')->assertOk()->assertJsonPath('data.profil.nomorTelepon', '0815 1121 0060');
});

it('memvalidasi profil klinik', function () {
    $token = ikToken();

    $this->withToken($token)->post('/api/informasi-klinik/profil', ikProfil([
        'namaKlinik' => '', 'email' => 'bukan-email', 'nomorTelepon' => 'abc',
        'logo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
    ]), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['namaKlinik', 'email', 'nomorTelepon', 'logo']);

    $this->withToken($token)->post('/api/informasi-klinik/profil', ikProfil(['logo' => UploadedFile::fake()->image('besar.png')->size(3000)]), ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['logo']);
});

it('menyimpan dan memvalidasi pengaturan teks berjalan', function () {
    $token = ikToken(UserRole::AdminSistem);

    $this->withToken($token)->getJson('/api/informasi-klinik')->assertOk()
        ->assertJsonPath('data.teksBerjalan', ['aktif' => true, 'kecepatan' => 'normal', 'jedaMs' => 1200]);

    $this->withToken($token)->putJson('/api/informasi-klinik/teks-berjalan', ['aktif' => false, 'kecepatan' => 'kilat', 'jedaMs' => 50])
        ->assertUnprocessable()->assertJsonValidationErrors(['kecepatan', 'jedaMs']);

    $this->withToken($token)->putJson('/api/informasi-klinik/teks-berjalan', ['aktif' => false, 'kecepatan' => 'cepat', 'jedaMs' => 800])
        ->assertOk()->assertJsonPath('data', ['aktif' => false, 'kecepatan' => 'cepat', 'jedaMs' => 800]);

    expect(AuditLog::where('action', 'clinic_info.ticker.update')->exists())->toBeTrue();
});

it('mengelola informasi layar antrean dan hanya informasi aktif yang publik', function () {
    $token = ikToken();

    $this->withToken($token)->postJson('/api/informasi-klinik/informasi', ['kategori' => 'jam_operasional', 'judul' => '', 'deskripsi' => '', 'urutan' => 'satu', 'status' => 'tampil'])
        ->assertUnprocessable()->assertJsonValidationErrors(['judul', 'deskripsi', 'urutan', 'status']);

    $id = $this->withToken($token)->postJson('/api/informasi-klinik/informasi', [
        'kategori' => 'jam_operasional', 'judul' => 'Poli Umum · Senin–Jumat', 'deskripsi' => 'Rawat jalan reguler',
        'kontakAtauJam' => '08:00–17:00 WIB', 'urutan' => '01', 'status' => 'aktif',
    ])->assertCreated()
        ->assertJsonPath('data.urutan', 1)
        ->assertJsonPath('data.diperbaruiOleh', 'ik_admin@klinik.test')
        ->json('data.id');

    $this->withToken($token)->postJson('/api/informasi-klinik/informasi', [
        'kategori' => 'teks_berjalan', 'judul' => 'Draf', 'deskripsi' => 'Belum tayang', 'urutan' => 2, 'status' => 'nonaktif',
    ])->assertCreated();

    // Kategori tidak bisa dipindah saat diubah.
    $this->withToken($token)->putJson("/api/informasi-klinik/informasi/{$id}", ['kategori' => 'teks_berjalan', 'judul' => 'X', 'deskripsi' => 'Y', 'urutan' => 1, 'status' => 'aktif'])
        ->assertUnprocessable()->assertJsonValidationErrors(['kategori']);
    $this->withToken($token)->putJson("/api/informasi-klinik/informasi/{$id}", ['judul' => 'Poli Umum', 'deskripsi' => 'Rawat jalan', 'kontakAtauJam' => '08:00–16:00 WIB', 'urutan' => '03', 'status' => 'aktif'])
        ->assertOk()->assertJsonPath('data.judul', 'Poli Umum')->assertJsonPath('data.kategori', 'jam_operasional');

    $publik = $this->getJson('/api/informasi-klinik/publik')->assertOk();
    expect($publik->json('data.jamOperasional'))->toHaveCount(1)
        ->and($publik->json('data.jamOperasional.0.kontakAtauJam'))->toBe('08:00–16:00 WIB')
        ->and($publik->json('data.teksBerjalan.pesan'))->toBe([]);

    $this->withToken($token)->deleteJson("/api/informasi-klinik/informasi/{$id}")->assertOk();
    $this->withToken($token)->deleteJson("/api/informasi-klinik/informasi/{$id}")->assertNotFound();
    expect(ClinicDisplayInfo::count())->toBe(1)
        ->and(AuditLog::where('action', 'like', 'clinic_info.item.%')->pluck('action')->sort()->values()->all())
        ->toBe(['clinic_info.item.create', 'clinic_info.item.create', 'clinic_info.item.delete', 'clinic_info.item.update']);
});
