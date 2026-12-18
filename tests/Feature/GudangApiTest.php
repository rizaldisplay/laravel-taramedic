<?php

use App\Enums\UserRole;
use App\Models\DrugProduct;
use App\Models\StockLedger;
use App\Models\User;
use App\Models\Warehouse;

/**
 * Persediaan > Gudang (/api/gudang): otorisasi, validasi & keunikan tanpa peka huruf, ganti nama ikut
 * memperbarui dokumen/ledger, arsip ditolak saat masih ada saldo, hapus permanen hanya bila belum dipakai,
 * serta form pengadaan hanya menerima gudang aktif.
 */
function gdgUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function gdgAs(User $user)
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

function gdgLedger(string $gudang, int $produkId, int $jumlah): void
{
    StockLedger::create([
        'gudang' => $gudang, 'drug_product_id' => $produkId, 'satuan' => 'Box', 'nomor_batch' => 'B-1',
        'jumlah' => $jumlah, 'jenis' => 'penerimaan', 'sumber_type' => 'test', 'sumber_id' => 1, 'created_at' => now(),
    ]);
}

beforeEach(function () {
    $this->pengadaan = gdgUser(UserRole::Pengadaan, 'pengadaan_gdg');
    $this->farmasi = gdgUser(UserRole::Farmasi, 'farmasi_gdg');
    $this->perawat = gdgUser(UserRole::Perawat, 'perawat_gdg');
    $this->produk = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-GDG', 'name' => 'Ambroxol 30 mg', 'active_ingredient' => 'Ambroxol',
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet',
    ]);
});

it('membuat gudang awal dari migrasi dan membatasi akses per peran', function () {
    // Database kosong: migrasi membuat "Depo Farmasi" (nilai bawaan form pengadaan).
    expect(Warehouse::query()->pluck('kode', 'nama')->all())->toBe(['Depo Farmasi' => 'GDF']);

    gdgAs($this->perawat)->getJson('/api/gudang')->assertForbidden();

    gdgAs($this->farmasi)->getJson('/api/gudang')->assertOk()
        ->assertJsonPath('bisaKelola', false)
        ->assertJsonPath('ringkasan.total', 1)
        ->assertJsonPath('data.0.tipe', 'farmasi')
        ->assertJsonPath('data.0.tipeLabel', 'Depo Farmasi')
        ->assertJsonPath('data.0.dipakai', false);
    gdgAs($this->farmasi)->postJson('/api/gudang', ['kode' => 'GDU', 'nama' => 'Gudang Umum', 'tipe' => 'umum', 'lokasi' => 'Lt. 1'])
        ->assertForbidden();

    gdgAs($this->pengadaan)->getJson('/api/gudang')->assertOk()->assertJsonPath('bisaKelola', true)
        ->assertJsonCount(4, 'tipe');
});

it('memvalidasi isian dan menolak kode/nama ganda tanpa peka huruf', function () {
    gdgAs($this->pengadaan)->postJson('/api/gudang', ['kode' => 'x', 'nama' => '', 'tipe' => 'lain', 'lokasi' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors(['kode', 'nama', 'tipe', 'lokasi']);

    gdgAs($this->pengadaan)->postJson('/api/gudang', ['kode' => 'gdf', 'nama' => 'DEPO farmasi', 'tipe' => 'farmasi', 'lokasi' => 'Klinik'])
        ->assertUnprocessable()->assertJsonValidationErrors(['kode', 'nama']);

    $baru = gdgAs($this->pengadaan)->postJson('/api/gudang', [
        'kode' => ' gdu ', 'nama' => '  Gudang   Umum ', 'tipe' => 'umum', 'lokasi' => 'Lantai 1', 'catatan' => '',
    ])->assertCreated()->assertJsonPath('kode', 'GDU')->assertJsonPath('nama', 'Gudang Umum')
        ->assertJsonPath('status', 'aktif')->assertJsonPath('catatan', null)->json();

    // Ubah tanpa mengganti kode/nama sendiri tidak dianggap ganda.
    gdgAs($this->pengadaan)->putJson("/api/gudang/{$baru['id']}", ['kode' => 'GDU', 'nama' => 'Gudang Umum', 'tipe' => 'gudang_utama', 'lokasi' => 'Lantai 2'])
        ->assertOk()->assertJsonPath('tipe', 'gudang_utama')->assertJsonPath('lokasi', 'Lantai 2');
});

it('mengganti nama gudang di semua dokumen dan ledger', function () {
    $gdf = Warehouse::query()->where('kode', 'GDF')->first();
    gdgLedger('Depo Farmasi', $this->produk->id, 5);
    gdgLedger('Gudang Lain', $this->produk->id, 7);

    gdgAs($this->pengadaan)->putJson("/api/gudang/{$gdf->id}", ['kode' => 'GDF', 'nama' => 'Depo Farmasi Utama', 'tipe' => 'farmasi', 'lokasi' => 'Klinik'])
        ->assertOk()->assertJsonPath('nama', 'Depo Farmasi Utama')->assertJsonPath('dipakai', true);

    expect(StockLedger::query()->where('gudang', 'Depo Farmasi Utama')->sum('jumlah'))->toEqual(5)
        ->and(StockLedger::query()->where('gudang', 'Depo Farmasi')->count())->toBe(0)
        ->and(StockLedger::query()->where('gudang', 'Gudang Lain')->sum('jumlah'))->toEqual(7);
});

it('menolak arsip selama ada saldo, dan hapus permanen hanya untuk gudang yang belum dipakai', function () {
    $gdf = Warehouse::query()->where('kode', 'GDF')->first();
    gdgLedger('Depo Farmasi', $this->produk->id, 5);

    gdgAs($this->pengadaan)->patchJson("/api/gudang/{$gdf->id}/status", ['status' => 'nonaktif'])
        ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    gdgAs($this->pengadaan)->deleteJson("/api/gudang/{$gdf->id}")
        ->assertUnprocessable()->assertJsonValidationErrors(['gudang']);

    // Saldo habis: boleh diarsipkan, tetap tidak bisa dihapus karena riwayat ledger.
    gdgLedger('Depo Farmasi', $this->produk->id, -5);
    gdgAs($this->pengadaan)->patchJson("/api/gudang/{$gdf->id}/status", ['status' => 'nonaktif'])
        ->assertOk()->assertJsonPath('status', 'nonaktif');
    gdgAs($this->pengadaan)->deleteJson("/api/gudang/{$gdf->id}")->assertUnprocessable();

    gdgAs($this->pengadaan)->getJson('/api/gudang?status=aktif')->assertOk()->assertJsonCount(0, 'data');
    gdgAs($this->pengadaan)->getJson('/api/gudang?status=nonaktif')->assertOk()->assertJsonCount(1, 'data');

    $baru = gdgAs($this->pengadaan)->postJson('/api/gudang', ['kode' => 'GDX', 'nama' => 'Gudang Coba', 'tipe' => 'umum', 'lokasi' => 'Klinik'])
        ->assertCreated()->json('id');
    gdgAs($this->pengadaan)->deleteJson("/api/gudang/{$baru}")->assertOk();
    expect(Warehouse::query()->whereKey($baru)->exists())->toBeFalse();
});

it('form pengadaan hanya menerima gudang aktif dengan ejaan resmi', function () {
    $gdf = Warehouse::query()->where('kode', 'GDF')->first();
    gdgAs($this->pengadaan)->postJson('/api/gudang', ['kode' => 'GDU', 'nama' => 'Gudang Umum', 'tipe' => 'umum', 'lokasi' => 'Klinik'])->assertCreated();
    gdgAs($this->pengadaan)->patchJson("/api/gudang/{$gdf->id}/status", ['status' => 'nonaktif'])->assertOk();

    gdgAs($this->farmasi)->getJson('/api/permintaan-pengadaan/opsi')->assertOk()->assertJsonPath('gudang', ['Gudang Umum']);

    $item = [['produkId' => $this->produk->id, 'satuan' => 'Tablet', 'jumlah' => 10]];
    gdgAs($this->farmasi)->postJson('/api/permintaan-pengadaan', ['gudang' => 'Depo Farmasi', 'prioritas' => 'normal', 'items' => $item])
        ->assertUnprocessable()->assertJsonValidationErrors(['gudang']);
    gdgAs($this->farmasi)->postJson('/api/permintaan-pengadaan', ['gudang' => 'Gudang Tak Ada', 'prioritas' => 'normal', 'items' => $item])
        ->assertUnprocessable()->assertJsonValidationErrors(['gudang']);
    gdgAs($this->farmasi)->postJson('/api/permintaan-pengadaan', ['gudang' => 'gudang umum', 'prioritas' => 'normal', 'items' => $item])
        ->assertCreated()->assertJsonPath('gudang', 'Gudang Umum');
});
