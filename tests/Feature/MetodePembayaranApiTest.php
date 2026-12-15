<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Pengaturan > Metode Pembayaran (/api/pengaturan/metode-pembayaran): transfer bank, debit/EDC, QRIS + gambar privat.
 */
function mbyrToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $user = User::factory()->role($role)->create(['username' => 'mp_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function mbyrData(array $o = []): array
{
    return array_replace_recursive([
        'transferBank' => ['aktif' => '1', 'namaMetode' => 'Transfer bank', 'namaBank' => 'Bank Mandiri', 'namaPemilikRekening' => 'Klinik Taramedic', 'nomorRekening' => '950-221 081115', 'petunjuk' => ''],
        'debitEdc' => ['aktif' => '0', 'namaMetode' => 'Kartu debit', 'namaMerchant' => '', 'idTerminal' => '', 'petunjuk' => ''],
        'qris' => ['aktif' => '0', 'namaMetode' => 'QRIS', 'namaMerchant' => '', 'idMerchant' => '', 'petunjuk' => ''],
    ], $o);
}

beforeEach(fn () => Storage::fake('local'));

it('menolak tanpa token dan peran yang tidak berhak', function () {
    $this->getJson('/api/pengaturan/metode-pembayaran')->assertUnauthorized();

    $token = mbyrToken(UserRole::Dokter);
    $this->withToken($token)->getJson('/api/pengaturan/metode-pembayaran')->assertForbidden();
    $this->withToken($token)->postJson('/api/pengaturan/metode-pembayaran', mbyrData())->assertForbidden();
});

it('kasir hanya bisa membaca', function () {
    $token = mbyrToken(UserRole::Kasir);

    $this->withToken($token)->getJson('/api/pengaturan/metode-pembayaran')
        ->assertOk()->assertJsonPath('data.bisaKelola', false)->assertJsonPath('data.qris.namaMetode', 'QRIS')
        ->assertJsonPath('data.transferBank.aktif', false);
    $this->withToken($token)->postJson('/api/pengaturan/metode-pembayaran', mbyrData())->assertForbidden();
});

it('menyimpan metode pembayaran dengan audit', function () {
    $token = mbyrToken(UserRole::AdminSistem);

    $this->withToken($token)->postJson('/api/pengaturan/metode-pembayaran', mbyrData())
        ->assertOk()
        ->assertJsonPath('data.transferBank.nomorRekening', '950221081115')
        ->assertJsonPath('data.transferBank.aktif', true)
        ->assertJsonPath('data.bisaKelola', true);

    $this->withToken($token)->getJson('/api/pengaturan/metode-pembayaran')->assertJsonPath('data.transferBank.namaBank', 'Bank Mandiri');
    expect(AuditLog::query()->where('action', 'payment_methods.update')->exists())->toBeTrue();
});

it('memvalidasi field wajib metode aktif dan format', function () {
    $token = mbyrToken();

    $this->withToken($token)->postJson('/api/pengaturan/metode-pembayaran', mbyrData([
        'transferBank' => ['namaBank' => '', 'nomorRekening' => '12ab'],
        'debitEdc' => ['aktif' => '1', 'namaMerchant' => '', 'idTerminal' => 'EDC 01!'],
        'qris' => ['idMerchant' => 'ID 123'],
    ]))->assertUnprocessable()->assertJsonValidationErrors([
        'transferBank.namaBank', 'transferBank.nomorRekening', 'debitEdc.namaMerchant', 'debitEdc.idTerminal', 'qris.idMerchant',
    ]);

    // Metode nonaktif boleh kosong.
    $this->withToken($token)->postJson('/api/pengaturan/metode-pembayaran', mbyrData(['transferBank' => ['aktif' => '0', 'namaBank' => '', 'nomorRekening' => '']]))->assertOk();
});

it('mengunggah, menyajikan lewat URL bertanda tangan, mengganti, dan menghapus gambar QRIS', function () {
    $token = mbyrToken();

    // QRIS aktif tanpa gambar ditolak.
    $this->withToken($token)->post('/api/pengaturan/metode-pembayaran', mbyrData(['qris' => ['aktif' => '1', 'namaMerchant' => 'Klinik']]), ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('qrisGambar');

    $res = $this->withToken($token)->post('/api/pengaturan/metode-pembayaran', [
        ...mbyrData(['qris' => ['aktif' => '1', 'namaMerchant' => 'Klinik', 'idMerchant' => 'ID1023245789123']]),
        'qrisGambar' => UploadedFile::fake()->image('qris-klinik.png', 400, 600),
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.qris.namaFile', 'qris-klinik.png');

    $url = $res->json('data.qris.gambarUrl');
    expect($url)->toContain('signature=');
    $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get('/api/pengaturan/metode-pembayaran/qris?v=x')->assertForbidden(); // tanpa tanda tangan
    expect(Storage::disk('local')->allFiles('payment/qris'))->toHaveCount(1);

    // Ganti: file lama dibuang.
    $this->withToken($token)->post('/api/pengaturan/metode-pembayaran', [
        ...mbyrData(['qris' => ['aktif' => '1', 'namaMerchant' => 'Klinik']]),
        'qrisGambar' => UploadedFile::fake()->image('baru.jpg'),
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.qris.namaFile', 'baru.jpg');
    expect(Storage::disk('local')->allFiles('payment/qris'))->toHaveCount(1);

    // Hapus gambar saat QRIS masih aktif ditolak; setelah dinonaktifkan boleh.
    $this->withToken($token)->post('/api/pengaturan/metode-pembayaran', [...mbyrData(['qris' => ['aktif' => '1', 'namaMerchant' => 'Klinik']]), 'hapusGambarQris' => '1'], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('qrisGambar');
    $this->withToken($token)->post('/api/pengaturan/metode-pembayaran', [...mbyrData(), 'hapusGambarQris' => '1'], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.qris.gambarUrl', null);
    expect(Storage::disk('local')->allFiles('payment/qris'))->toHaveCount(0);
});

it('menolak gambar QRIS selain PNG/JPEG/WebP dan di atas 5 MiB', function () {
    $token = mbyrToken();

    $this->withToken($token)->post('/api/pengaturan/metode-pembayaran', [...mbyrData(), 'qrisGambar' => UploadedFile::fake()->create('qris.svg', 10, 'image/svg+xml')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('qrisGambar');
    $this->withToken($token)->post('/api/pengaturan/metode-pembayaran', [...mbyrData(), 'qrisGambar' => UploadedFile::fake()->image('besar.png')->size(6000)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('qrisGambar');
});
