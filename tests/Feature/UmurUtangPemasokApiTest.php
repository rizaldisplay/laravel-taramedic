<?php

use App\Enums\UserRole;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;

/**
 * Umur Utang Pemasok (/api/umur-utang-pemasok): otorisasi, hanya faktur terbuka, pengelompokan per rentang
 * hari lewat jatuh tempo (termasuk batas rentang), filter rentang & pencarian, serta ringkasan.
 */
function aguUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function aguAs(User $user)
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
    buatGudang();
    $this->pengadaan = aguUser(UserRole::Pengadaan, 'pengadaan_agu');
    $farmasi = aguUser(UserRole::Farmasi, 'farmasi_agu');
    $produk = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-AGU', 'name' => 'Ambroxol 30 mg', 'active_ingredient' => 'Ambroxol',
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet',
    ]);
    DrugProductPackaging::create(['drug_product_id' => $produk->id, 'satuan' => 'Box', 'kode' => 'BOX-AGU', 'isi' => 100, 'is_active' => true]);
    $alk = Supplier::create(['kode' => 'SUP-AGU', 'nama' => 'PT Alkesindo', 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true]);
    $sehat = Supplier::create(['kode' => 'SUP-AGU2', 'nama' => 'CV Sehat', 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true]);

    $buat = function (Supplier $s, string $nomor, int $hariTerlambat, int $nilai, string $status = 'belum_dibayar', int $dibayar = 0) use ($farmasi, $produk) {
        $gr = aguAs($farmasi)->postJson('/api/penerimaan-barang', [
            'pemasokId' => $s->id, 'gudang' => 'Depo Farmasi', 'tanggalTerima' => now()->format('Y-m-d'), 'posting' => true,
            'items' => [['produkId' => $produk->id, 'satuan' => 'Box', 'nomorBatch' => 'B-'.$nomor,
                'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 1, 'hargaSatuan' => $nilai]],
        ])->assertCreated()->json();
        $id = aguAs($this->pengadaan)->postJson('/api/faktur-pemasok', [
            'penerimaanId' => $gr['id'], 'nomorFaktur' => $nomor, 'tanggalFaktur' => now()->format('Y-m-d'),
            'jatuhTempo' => now()->format('Y-m-d'), 'posting' => $status !== 'draft',
            'items' => [['penerimaanItemId' => $gr['items'][0]['id'], 'jumlah' => 1, 'hargaSatuan' => $nilai]],
        ])->assertCreated()->json('id');
        // Jatuh tempo & pembayaran diatur langsung (alur bayar diuji di PembayaranPemasokApiTest).
        $data = ['jatuh_tempo' => today()->subDays($hariTerlambat)->toDateString()];
        if ($status !== 'draft') {
            $data += ['status' => $status, 'dibayar' => $dibayar];
        }
        SupplierInvoice::whereKey($id)->update($data);
    };

    $buat($alk, 'INV-BELUM', -5, 100000);              // belum jatuh tempo
    $buat($alk, 'INV-HARIINI', 0, 50000);             // jatuh tempo hari ini = belum jatuh tempo
    $buat($alk, 'INV-1', 1, 200000, 'dibayar_sebagian', 50000); // 1-30, sisa 150.000
    $buat($sehat, 'INV-30', 30, 300000);              // 1-30
    $buat($sehat, 'INV-31', 31, 400000);              // 31-60
    $buat($alk, 'INV-75', 75, 500000);                // 61-90
    $buat($sehat, 'INV-120', 120, 600000);            // >90
    $buat($alk, 'INV-LUNAS', 200, 700000, 'lunas', 700000);  // tidak tampil
    $buat($alk, 'INV-DRAFT', 200, 800000, 'draft');           // tidak tampil
});

it('membatasi akses', function () {
    aguAs(aguUser(UserRole::Farmasi, 'farmasi2_agu'))->getJson('/api/umur-utang-pemasok')->assertForbidden();
    aguAs(aguUser(UserRole::Kasir, 'kasir_agu'))->getJson('/api/umur-utang-pemasok')->assertForbidden();
    aguAs($this->pengadaan)->getJson('/api/umur-utang-pemasok?rentang=bebas')->assertUnprocessable()->assertJsonValidationErrors(['rentang']);
});

it('mengelompokkan faktur terbuka per rentang umur', function () {
    $res = aguAs($this->pengadaan)->getJson('/api/umur-utang-pemasok')->assertOk()
        ->assertJsonPath('posisiPer', today()->toDateString())
        ->assertJsonPath('meta.totalData', 7)
        ->assertJsonPath('ringkasan.totalFaktur', 7)
        ->assertJsonPath('ringkasan.totalSisa', 2100000)
        ->assertJsonPath('ringkasan.rentang.belum_jatuh_tempo.jumlah', 2)
        ->assertJsonPath('ringkasan.rentang.belum_jatuh_tempo.sisa', 150000)
        ->assertJsonPath('ringkasan.rentang.1_30_hari.jumlah', 2)
        ->assertJsonPath('ringkasan.rentang.1_30_hari.sisa', 450000)
        ->assertJsonPath('ringkasan.rentang.31_60_hari.jumlah', 1)
        ->assertJsonPath('ringkasan.rentang.61_90_hari.sisa', 500000)
        ->assertJsonPath('ringkasan.rentang.lebih_90_hari.jumlah', 1);

    // Urut dari jatuh tempo paling lama.
    $data = collect($res->json('data'))->keyBy('nomorFaktur');
    expect($res->json('data.0.nomorFaktur'))->toBe('INV-120')
        ->and($data['INV-120']['hariTerlambat'])->toBe(120)->and($data['INV-120']['rentang'])->toBe('lebih_90_hari')
        ->and($data['INV-31']['rentang'])->toBe('31_60_hari')
        ->and($data['INV-30']['rentang'])->toBe('1_30_hari')
        ->and($data['INV-HARIINI']['hariTerlambat'])->toBe(0)->and($data['INV-HARIINI']['rentang'])->toBe('belum_jatuh_tempo')
        ->and($data['INV-BELUM']['hariTerlambat'])->toBe(-5)
        ->and($data['INV-1']['sisa'])->toEqual(150000)->and($data['INV-1']['statusLabel'])->toBe('Dibayar Sebagian')
        ->and($data)->not->toHaveKey('INV-LUNAS')->not->toHaveKey('INV-DRAFT');
});

it('memfilter per rentang dan pencarian, ringkasan mengikuti pencarian', function () {
    $api = aguAs($this->pengadaan);
    $api->getJson('/api/umur-utang-pemasok?rentang=1_30_hari')->assertOk()
        ->assertJsonPath('meta.totalData', 2)
        ->assertJsonPath('ringkasan.totalFaktur', 7); // ringkasan tidak mengikuti filter rentang

    $api->getJson('/api/umur-utang-pemasok?search=sehat')->assertOk()
        ->assertJsonPath('meta.totalData', 3)
        ->assertJsonPath('ringkasan.totalSisa', 1300000)
        ->assertJsonPath('ringkasan.rentang.belum_jatuh_tempo.jumlah', 0);

    $api->getJson('/api/umur-utang-pemasok?search=sehat&rentang=lebih_90_hari')->assertOk()
        ->assertJsonPath('meta.totalData', 1)->assertJsonPath('data.0.nomorFaktur', 'INV-120');
});
