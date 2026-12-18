<?php

use App\Enums\UserRole;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\StockLedger;
use App\Models\User;

/**
 * Persediaan > Obat dan Alkes & BMHP (/api/item-persediaan): produk dipilah menurut kelas, saldo agregat semua gudang
 * dikonversi ke satuan dasar (satuan tak dikenal ditandai), jumlah batch bersaldo, stok minimum, dan hak akses.
 */
function ipsUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function ipsAs(User $user)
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

function ipsProduk(string $kode, string $nama, string $kelas, string $satuanDasar, bool $aktif = true): DrugProduct
{
    return DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => $kode, 'name' => $nama, 'active_ingredient' => $nama, 'dosage_form' => 'Tablet',
        'routes' => [], 'kelas' => $kelas, 'kategori' => 'Umum', 'satuan_dasar' => $satuanDasar, 'is_active' => $aktif,
    ]);
}

function ipsLedger(DrugProduct $p, string $gudang, string $satuan, string $batch, int $jumlah): void
{
    StockLedger::create([
        'gudang' => $gudang, 'drug_product_id' => $p->id, 'satuan' => $satuan, 'nomor_batch' => $batch,
        'jumlah' => $jumlah, 'jenis' => 'penerimaan', 'sumber_type' => 'test', 'sumber_id' => 1, 'created_at' => now(),
    ]);
}

beforeEach(function () {
    $this->farmasi = ipsUser(UserRole::Farmasi, 'farmasi_ips');
    $this->pengadaan = ipsUser(UserRole::Pengadaan, 'pengadaan_ips');
    $this->perawat = ipsUser(UserRole::Perawat, 'perawat_ips');

    $this->ambroxol = ipsProduk('OBT-1', 'Ambroxol 30 mg', 'Obat', 'Tablet');
    DrugProductPackaging::create(['drug_product_id' => $this->ambroxol->id, 'satuan' => 'Box', 'kode' => 'BOX', 'isi' => 100, 'is_active' => true]);
    $this->kasa = ipsProduk('BHP-1', 'Kasa Steril', 'BMHP', 'Lembar');
    $this->tensi = ipsProduk('ALK-1', 'Tensimeter Digital', 'Alkes', 'Unit');
    ipsProduk('OBT-2', 'Obat Lama', 'Obat', 'Tablet', false);

    // Ambroxol: 2 Box di Depo + 30 Tablet di Gudang = 230 Tablet; satu batch habis; satuan "Strip" tidak dikenal.
    ipsLedger($this->ambroxol, 'Depo Farmasi', 'Box', 'B-1', 2);
    ipsLedger($this->ambroxol, 'Gudang Umum', 'Tablet', 'B-2', 30);
    ipsLedger($this->ambroxol, 'Depo Farmasi', 'Box', 'B-3', 1);
    ipsLedger($this->ambroxol, 'Depo Farmasi', 'Box', 'B-3', -1);
    ipsLedger($this->ambroxol, 'Depo Farmasi', 'Strip', 'B-4', 5);
    ipsLedger($this->kasa, 'Depo Farmasi', 'Lembar', 'K-1', 40);
});

it('memilah produk per kelas, menghitung saldo agregat satuan dasar, dan membatasi akses', function () {
    ipsAs($this->perawat)->getJson('/api/item-persediaan?jenis=obat')->assertForbidden();
    ipsAs($this->farmasi)->getJson('/api/item-persediaan')->assertUnprocessable()->assertJsonValidationErrors(['jenis']);
    ipsAs($this->farmasi)->getJson('/api/item-persediaan?jenis=obat&kelas=Alkes')->assertUnprocessable()->assertJsonValidationErrors(['kelas']);

    $res = ipsAs($this->farmasi)->getJson('/api/item-persediaan?jenis=obat&status=aktif')->assertOk()
        ->assertJsonPath('meta.totalData', 1)->assertJsonPath('bisaKelola', true)->assertJsonPath('bisaArsipkan', true)
        ->assertJsonPath('data.0.kode', 'OBT-1')
        ->assertJsonPath('data.0.saldoAgregat', 230)
        ->assertJsonPath('data.0.satuanDasar', 'Tablet')
        ->assertJsonPath('data.0.satuanTakDikenal', true)
        ->assertJsonPath('data.0.jumlahBatch', 3);
    expect(collect($res->json('data.0.saldoPerSatuan'))->pluck('jumlah', 'satuan')->all())->toBe(['Box' => 2, 'Strip' => 5, 'Tablet' => 30]);

    ipsAs($this->farmasi)->getJson('/api/item-persediaan?jenis=obat')->assertOk()->assertJsonPath('meta.totalData', 2)
        ->assertJsonPath('data.1.status', 'nonaktif');

    ipsAs($this->pengadaan)->getJson('/api/item-persediaan?jenis=alkes_bmhp')->assertOk()
        ->assertJsonPath('meta.totalData', 2)->assertJsonPath('bisaArsipkan', false)
        ->assertJsonPath('data.0.nama', 'Kasa Steril')->assertJsonPath('data.0.saldoAgregat', 40)
        ->assertJsonPath('data.1.nama', 'Tensimeter Digital')->assertJsonPath('data.1.saldoAgregat', 0);
    ipsAs($this->pengadaan)->getJson('/api/item-persediaan?jenis=alkes_bmhp&kelas=Alkes')->assertOk()->assertJsonPath('meta.totalData', 1);
    ipsAs($this->pengadaan)->getJson('/api/item-persediaan?jenis=alkes_bmhp&search=kasa')->assertOk()->assertJsonPath('meta.totalData', 1);
});

it('mengatur stok minimum dan menandai saldo di bawahnya', function () {
    ipsAs($this->perawat)->patchJson("/api/item-persediaan/{$this->kasa->id}/stok-minimum", ['stokMinimum' => 50])->assertForbidden();
    ipsAs($this->farmasi)->patchJson("/api/item-persediaan/{$this->kasa->id}/stok-minimum", ['stokMinimum' => -1])
        ->assertUnprocessable()->assertJsonValidationErrors(['stokMinimum']);

    ipsAs($this->pengadaan)->patchJson("/api/item-persediaan/{$this->kasa->id}/stok-minimum", ['stokMinimum' => 50])->assertOk()
        ->assertJsonPath('stokMinimum', 50)->assertJsonPath('dibawahMinimum', true);
    ipsAs($this->pengadaan)->patchJson("/api/item-persediaan/{$this->kasa->id}/stok-minimum", ['stokMinimum' => 40])->assertOk()
        ->assertJsonPath('dibawahMinimum', false);
    ipsAs($this->pengadaan)->patchJson("/api/item-persediaan/{$this->kasa->id}/stok-minimum", ['stokMinimum' => null])->assertOk()
        ->assertJsonPath('stokMinimum', null)->assertJsonPath('dibawahMinimum', false);

    expect($this->kasa->fresh()->stok_minimum)->toBeNull();
});
