<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Poli;
use App\Models\PublicDevice;
use App\Models\User;

/**
 * Pengaturan > Manajemen Perangkat Publik (/api/perangkat-publik/*): daftar + kode pairing,
 * pairing lewat kode admin & QR, nonaktif/cabut, cookie HttpOnly perangkat, mode wajib.
 */
function ppbLupakan(): void
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
}

function ppbToken(UserRole $role = UserRole::Admin): string
{
    ppbLupakan();
    $user = User::factory()->role($role)->create(['username' => 'ppb_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->withHeaders(['X-Device-Id' => 'ppb-device-'.$role->value])
        ->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    ppbLupakan();

    return $token;
}

function ppbAdmin(string $token, string $method, string $url, array $data = [])
{
    ppbLupakan();
    $res = test()->withToken($token)->json($method, $url, $data);
    ppbLupakan();

    return $res;
}

/** Request perangkat publik tanpa token staf, dengan cookie mentah (api tidak mengenkripsi cookie). */
function ppbPerangkat(string $method, string $url, array $cookies = [], array $data = [], array $headers = [])
{
    ppbLupakan();
    // Cookie test menempel antar-request: selalu timpa keduanya (kosong = tidak ada).
    $t = test()->withCredentials()->withUnencryptedCookies($cookies + ['taramedic_perangkat' => ''])
        ->withHeaders($headers + ['X-Pairing-Secret' => '', 'X-Perangkat-Token' => '']);

    return $t->withHeaders(['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36'])->json($method, $url, $data);
}

function ppbDaftar(string $token, array $o = [])
{
    return ppbAdmin($token, 'POST', '/api/perangkat-publik', array_merge(['nama' => 'Kiosk Pendaftaran 1', 'jenis' => 'kiosk', 'unit' => 'all'], $o));
}

it('menolak tanpa token dan peran yang tidak berhak', function () {
    $this->getJson('/api/perangkat-publik')->assertUnauthorized();

    $t = ppbToken(UserRole::Pendaftaran);
    ppbAdmin($t, 'GET', '/api/perangkat-publik')->assertForbidden();
    ppbDaftar($t)->assertForbidden();
    ppbAdmin($t, 'POST', '/api/perangkat-publik/permintaan/periksa', ['kode' => 'ABCD-2345'])->assertForbidden();
});

it('mendaftarkan perangkat, kode hanya tampil sekali, dan perangkat terhubung dengan kode itu', function () {
    $t = ppbToken();
    $poli = Poli::query()->create(['kode' => 'PX-1', 'name' => 'Pendaftaran', 'is_active' => true]);

    $res = ppbDaftar($t, ['unit' => "poli-{$poli->id}"])->assertCreated()
        ->assertJsonPath('data.status', 'menunggu')
        ->assertJsonPath('data.unitLabel', 'Pendaftaran')
        ->assertJsonPath('data.jenisLabel', 'Mesin Antrean');
    $kode = $res->json('kode');
    expect($kode)->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/')
        ->and($res->json('data.kodeBerlakuSampai'))->not->toBeNull();

    $daftar = ppbAdmin($t, 'GET', '/api/perangkat-publik')->assertOk()->assertJsonPath('ringkasan.menunggu', 1);
    expect($daftar->getContent())->not->toContain($kode)->not->toContain('kode_hash');

    ppbPerangkat('POST', '/api/perangkat-publik/aktivasi', [], ['kode' => 'ZZZZ-9999'])->assertUnprocessable()->assertJsonValidationErrors('kode');

    $aktif = ppbPerangkat('POST', '/api/perangkat-publik/aktivasi', [], ['kode' => strtolower(str_replace('-', ' ', $kode))])
        ->assertOk()->assertJsonPath('data.nama', 'Kiosk Pendaftaran 1')->assertJsonPath('data.jenis', 'kiosk');
    $cookie = $aktif->getCookie('taramedic_perangkat', false);
    expect($cookie->isHttpOnly())->toBeTrue()->and(strlen($cookie->getValue()))->toBe(64);
    // Salinan token di body untuk header X-Perangkat-Token (frontend & API beda site).
    expect($aktif->json('data.token'))->toBe($cookie->getValue());

    // Kode sekali pakai.
    ppbPerangkat('POST', '/api/perangkat-publik/aktivasi', [], ['kode' => $kode])->assertUnprocessable();

    ppbPerangkat('GET', '/api/perangkat-publik/saya', ['taramedic_perangkat' => $cookie->getValue()])
        ->assertOk()->assertJsonPath('data.terhubung', true)->assertJsonPath('data.perangkat.unitLabel', 'Pendaftaran');
    ppbPerangkat('GET', '/api/perangkat-publik/saya')->assertOk()->assertJsonPath('data.terhubung', false)->assertJsonPath('data.perangkat', null);

    $device = PublicDevice::firstOrFail();
    expect($device->status->value)->toBe('aktif')->and($device->token_hash)->not->toBe($cookie->getValue());
    expect(AuditLog::where('action', 'public_device.create')->exists())->toBeTrue()
        ->and(AuditLog::where('action', 'public_device.paired')->exists())->toBeTrue();
});

it('memasangkan lewat QR: perangkat meminta kode, admin memeriksa lalu menghubungkan', function () {
    $t = ppbToken(UserRole::AdminSistem);
    $id = ppbDaftar($t, ['nama' => 'Layar Pendaftaran', 'jenis' => 'display'])->json('data.id');

    $minta = ppbPerangkat('POST', '/api/perangkat-publik/permintaan')->assertOk();
    $kode = $minta->json('data.kode');
    $rahasia = $minta->json('data.rahasia');
    expect($rahasia)->toBeString()->toHaveLength(48);
    $poll = fn () => ppbPerangkat('GET', '/api/perangkat-publik/permintaan/status', [], [], ['X-Pairing-Secret' => $rahasia]);

    $poll()->assertJsonPath('data.status', 'menunggu')->assertJsonPath('data.kode', $kode);
    ppbPerangkat('GET', '/api/perangkat-publik/permintaan/status')->assertJsonPath('data.status', 'kedaluwarsa');

    ppbAdmin($t, 'POST', '/api/perangkat-publik/permintaan/periksa', ['kode' => $kode])->assertOk()
        ->assertJsonPath('data.perangkat', 'Chrome 131 di Linux');
    ppbAdmin($t, 'POST', '/api/perangkat-publik/permintaan/periksa', ['kode' => 'ABCD-2345'])->assertUnprocessable();

    ppbAdmin($t, 'POST', "/api/perangkat-publik/{$id}/hubungkan", ['kode' => $kode])->assertOk();
    ppbAdmin($t, 'POST', "/api/perangkat-publik/{$id}/hubungkan", ['kode' => $kode])->assertUnprocessable();

    $status = $poll()
        ->assertOk()->assertJsonPath('data.status', 'terhubung')->assertJsonPath('data.perangkat.nama', 'Layar Pendaftaran');
    $token = $status->getCookie('taramedic_perangkat', false)->getValue();
    expect($status->json('data.token'))->toBe($token);

    ppbPerangkat('GET', '/api/perangkat-publik/saya', ['taramedic_perangkat' => $token])->assertJsonPath('data.terhubung', true);
    // Cadangan lintas site: token lewat header.
    ppbPerangkat('GET', '/api/perangkat-publik/saya', [], [], ['X-Perangkat-Token' => $token])->assertJsonPath('data.terhubung', true);
    ppbPerangkat('GET', '/api/perangkat-publik/saya', [], [], ['X-Perangkat-Token' => str_repeat('a', 64)])->assertJsonPath('data.terhubung', false);
    $poll()->assertJsonPath('data.status', 'kedaluwarsa');
});

it('nonaktifkan, aktifkan kembali, pair ulang, dan cabut', function () {
    $t = ppbToken();
    $res = ppbDaftar($t);
    $id = $res->json('data.id');
    $token = ppbPerangkat('POST', '/api/perangkat-publik/aktivasi', [], ['kode' => $res->json('kode')])->getCookie('taramedic_perangkat', false)->getValue();

    ppbAdmin($t, 'PATCH', "/api/perangkat-publik/{$id}/status", ['aktif' => true])->assertUnprocessable();
    ppbAdmin($t, 'PATCH', "/api/perangkat-publik/{$id}/status", ['aktif' => false])->assertOk()->assertJsonPath('data.status', 'nonaktif');
    ppbPerangkat('GET', '/api/perangkat-publik/saya', ['taramedic_perangkat' => $token])
        ->assertJsonPath('data.terhubung', false)->assertJsonPath('data.perangkat.status', 'nonaktif');
    ppbAdmin($t, 'PATCH', "/api/perangkat-publik/{$id}/status", ['aktif' => true])->assertOk()->assertJsonPath('data.status', 'aktif');

    // Jenis tidak bisa diubah setelah terhubung; nama bisa.
    ppbAdmin($t, 'PUT', "/api/perangkat-publik/{$id}", ['nama' => 'Kiosk Lobi', 'jenis' => 'display', 'unit' => 'all'])->assertUnprocessable()->assertJsonValidationErrors('jenis');
    ppbAdmin($t, 'PUT', "/api/perangkat-publik/{$id}", ['nama' => 'Kiosk Lobi', 'jenis' => 'kiosk', 'unit' => 'all'])->assertOk()->assertJsonPath('data.nama', 'Kiosk Lobi');

    $baru = ppbAdmin($t, 'POST', "/api/perangkat-publik/{$id}/kode")->assertOk()->assertJsonPath('data.status', 'menunggu');
    expect($baru->json('kode'))->toBeString();
    ppbPerangkat('GET', '/api/perangkat-publik/saya', ['taramedic_perangkat' => $token])->assertJsonPath('data.perangkat', null);

    ppbAdmin($t, 'POST', "/api/perangkat-publik/{$id}/cabut")->assertOk()->assertJsonPath('data.status', 'dicabut');
    ppbPerangkat('POST', '/api/perangkat-publik/aktivasi', [], ['kode' => $baru->json('kode')])->assertUnprocessable();
    ppbAdmin($t, 'POST', "/api/perangkat-publik/{$id}/kode")->assertUnprocessable();
    ppbAdmin($t, 'POST', "/api/perangkat-publik/{$id}/cabut")->assertUnprocessable();

    expect(AuditLog::whereIn('action', ['public_device.deactivate', 'public_device.activate', 'public_device.update', 'public_device.repair', 'public_device.revoke'])->count())->toBe(5);
});

it('memvalidasi input', function () {
    $t = ppbToken();
    ppbDaftar($t, ['nama' => '', 'jenis' => 'printer', 'unit' => ''])->assertUnprocessable()->assertJsonValidationErrors(['nama', 'jenis', 'unit']);
    ppbDaftar($t, ['unit' => 'poli-999'])->assertUnprocessable()->assertJsonValidationErrors('unit');
    ppbDaftar($t)->assertCreated();
    ppbDaftar($t, ['nama' => 'kiosk  pendaftaran 1'])->assertCreated(); // beda huruf besar: diterima, bandingkan di DB
    ppbDaftar($t)->assertUnprocessable()->assertJsonValidationErrors('nama');
    ppbAdmin($t, 'GET', '/api/perangkat-publik?status=hilang')->assertUnprocessable();
});

it('mode wajib: endpoint antrean publik hanya untuk perangkat aktif dengan jenis yang sesuai', function () {
    $t = ppbToken();
    $kiosk = ppbDaftar($t);
    $tokenKiosk = ppbPerangkat('POST', '/api/perangkat-publik/aktivasi', [], ['kode' => $kiosk->json('kode')])->getCookie('taramedic_perangkat', false)->getValue();

    // Mode transisi (default): tanpa cookie tetap boleh.
    ppbPerangkat('GET', '/api/queue-display/config')->assertOk();

    config(['perangkat_publik.wajib' => true]);
    ppbPerangkat('GET', '/api/queue-display/config')->assertUnauthorized()->assertJsonPath('error_code', 'perangkat_belum_terhubung');
    ppbPerangkat('GET', '/api/queue-display/config', ['taramedic_perangkat' => $tokenKiosk])->assertUnauthorized(); // kiosk bukan layar
    ppbPerangkat('POST', '/api/antrean/daftar', [], ['jenisPenjamin' => 'Umum'])->assertUnauthorized();

    $layar = ppbDaftar($t, ['nama' => 'Layar 1', 'jenis' => 'display']);
    $tokenLayar = ppbPerangkat('POST', '/api/perangkat-publik/aktivasi', [], ['kode' => $layar->json('kode')])->getCookie('taramedic_perangkat', false)->getValue();
    ppbPerangkat('GET', '/api/queue-display/config', ['taramedic_perangkat' => $tokenLayar])->assertOk();
    ppbPerangkat('GET', '/api/queue-display/config', [], [], ['X-Perangkat-Token' => $tokenLayar])->assertOk();
    ppbPerangkat('GET', '/api/perangkat-publik/saya', ['taramedic_perangkat' => $tokenLayar])->assertJsonPath('data.wajib', true);

    ppbAdmin($t, 'PATCH', '/api/perangkat-publik/'.$layar->json('data.id').'/status', ['aktif' => false])->assertOk();
    ppbPerangkat('GET', '/api/queue-display/config', ['taramedic_perangkat' => $tokenLayar])->assertUnauthorized();
});
