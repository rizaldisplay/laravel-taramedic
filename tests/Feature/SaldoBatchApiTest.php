<?php

use App\Enums\UserRole;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\StockLedger;
use App\Models\StockLot;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Persediaan\StokService;

/**
 * Persediaan > Saldo & Batch (/api/saldo-batch): saldo lot dari ledger (fisik, ditahan, tersedia, nilai unit,
 * kelayakan), filter, blokir/buka blokir beralasan, reservasi (batas tersedia, lot diblokir/kedaluwarsa, lepas),
 * dan reservasi aktif mengurangi stok tersedia untuk modul lain.
 */
function sbtUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function sbtAs(User $user)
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
    buatGudang('Depo Farmasi', 'Gudang Umum');
    $this->farmasi = sbtUser(UserRole::Farmasi, 'farmasi_sbt');
    $this->perawat = sbtUser(UserRole::Perawat, 'perawat_sbt');
    $this->produk = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-SBT', 'name' => 'Ambroxol 30 mg', 'active_ingredient' => 'Ambroxol',
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet',
    ]);
    DrugProductPackaging::create(['drug_product_id' => $this->produk->id, 'satuan' => 'Box', 'kode' => 'BOX-SBT', 'isi' => 100, 'is_active' => true]);
    $pemasok = Supplier::create(['kode' => 'SUP-SBT', 'nama' => 'PT Alkesindo', 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true]);

    // Penerimaan diposting: 50 Box batch B-1 @ Rp 12.500 di Depo Farmasi.
    sbtAs($this->farmasi)->postJson('/api/penerimaan-barang', [
        'pemasokId' => $pemasok->id, 'gudang' => 'Depo Farmasi', 'tanggalTerima' => now()->format('Y-m-d'), 'posting' => true,
        'items' => [['produkId' => $this->produk->id, 'satuan' => 'Box', 'nomorBatch' => 'B-1',
            'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 50, 'hargaSatuan' => 12500]],
    ])->assertCreated();

    $this->lot = ['gudang' => 'Depo Farmasi', 'produkId' => $this->produk->id, 'satuan' => 'Box', 'nomorBatch' => 'B-1'];
});

function sbtLedger(array $data): void
{
    StockLedger::create([...$data, 'jenis' => 'penerimaan', 'sumber_type' => 'test', 'sumber_id' => 1, 'created_at' => now()]);
}

it('menampilkan saldo lot dari ledger dan membatasi akses', function () {
    sbtAs($this->perawat)->getJson('/api/saldo-batch')->assertForbidden();

    // Lot kedaluwarsa di gudang lain + lot bersaldo nol.
    sbtLedger(['gudang' => 'Gudang Umum', 'drug_product_id' => $this->produk->id, 'satuan' => 'Box', 'nomor_batch' => 'OLD-1',
        'tanggal_kedaluwarsa' => today()->subDay()->toDateString(), 'jumlah' => 5]);
    sbtLedger(['gudang' => 'Gudang Umum', 'drug_product_id' => $this->produk->id, 'satuan' => 'Box', 'nomor_batch' => 'NOL-1', 'jumlah' => 3]);
    sbtLedger(['gudang' => 'Gudang Umum', 'drug_product_id' => $this->produk->id, 'satuan' => 'Box', 'nomor_batch' => 'NOL-1', 'jumlah' => -3]);

    $res = sbtAs($this->farmasi)->getJson('/api/saldo-batch')->assertOk()
        ->assertJsonPath('bisaKelola', true)->assertJsonPath('meta.totalData', 2)
        ->assertJsonPath('gudang', ['Depo Farmasi', 'Gudang Umum']);
    // FEFO: lot kedaluwarsa (terdekat) di atas.
    $res->assertJsonPath('data.0.nomorBatch', 'OLD-1')->assertJsonPath('data.0.kelayakan', 'kedaluwarsa')->assertJsonPath('data.0.tersedia', 0)
        ->assertJsonPath('data.0.nilaiUnit', null)
        ->assertJsonPath('data.1.nomorBatch', 'B-1')->assertJsonPath('data.1.fisik', 50)->assertJsonPath('data.1.tersedia', 50)
        ->assertJsonPath('data.1.kelayakan', 'layak')->assertJsonPath('data.1.produk.kode', 'OBT-SBT')
        ->assertJsonPath('data.1.kunci.produkId', (string) $this->produk->id);
    expect($res->json('data.1.nilaiUnit'))->toEqual(12500);

    sbtAs($this->farmasi)->getJson('/api/saldo-batch?saldoNol=1')->assertOk()->assertJsonPath('meta.totalData', 3);
    sbtAs($this->farmasi)->getJson('/api/saldo-batch?gudang=Depo%20Farmasi')->assertOk()->assertJsonPath('meta.totalData', 1);
    sbtAs($this->farmasi)->getJson('/api/saldo-batch?search=old')->assertOk()->assertJsonPath('meta.totalData', 1)
        ->assertJsonPath('data.0.nomorBatch', 'OLD-1');
});

it('memblokir dan membuka blokir lot dengan alasan', function () {
    sbtAs($this->farmasi)->postJson('/api/saldo-batch/blokir', $this->lot)->assertUnprocessable()->assertJsonValidationErrors(['alasan']);
    sbtAs($this->farmasi)->postJson('/api/saldo-batch/blokir', [...$this->lot, 'nomorBatch' => 'TIDAK-ADA', 'alasan' => 'Kemasan rusak'])
        ->assertUnprocessable()->assertJsonValidationErrors(['nomorBatch']);
    sbtAs($this->perawat)->postJson('/api/saldo-batch/blokir', [...$this->lot, 'alasan' => 'Kemasan rusak'])->assertForbidden();

    sbtAs($this->farmasi)->postJson('/api/saldo-batch/blokir', [...$this->lot, 'alasan' => 'Kemasan rusak'])->assertOk()
        ->assertJsonPath('kelayakan', 'diblokir')->assertJsonPath('tersedia', 0)->assertJsonPath('alasanBlokir', 'Kemasan rusak');
    sbtAs($this->farmasi)->postJson('/api/saldo-batch/blokir', [...$this->lot, 'alasan' => 'Kemasan rusak'])->assertUnprocessable();
    sbtAs($this->farmasi)->postJson('/api/saldo-batch/reservasi', [...$this->lot, 'jumlah' => 1, 'referensiTipe' => 'Resep', 'referensiKode' => 'R-1'])
        ->assertUnprocessable()->assertJsonValidationErrors(['jumlah']);

    sbtAs($this->farmasi)->postJson('/api/saldo-batch/buka-blokir', [...$this->lot, 'alasan' => 'Lolos pemeriksaan QC'])->assertOk()
        ->assertJsonPath('kelayakan', 'layak')->assertJsonPath('tersedia', 50)->assertJsonPath('alasanBlokir', null);
});

it('membuat dan melepas reservasi dalam batas stok tersedia', function () {
    sbtAs($this->farmasi)->postJson('/api/saldo-batch/reservasi', [...$this->lot, 'jumlah' => 51, 'referensiTipe' => 'Resep', 'referensiKode' => 'R-1'])
        ->assertUnprocessable()->assertJsonValidationErrors(['jumlah']);

    $r = sbtAs($this->farmasi)->postJson('/api/saldo-batch/reservasi', [...$this->lot, 'jumlah' => 20, 'referensiTipe' => 'Resep', 'referensiKode' => 'R-1'])
        ->assertCreated()->assertJsonPath('status', 'aktif')->assertJsonPath('jumlah', 20)->assertJsonPath('dibuatOleh', 'Farmasi_sbt')->json();

    sbtAs($this->farmasi)->getJson('/api/saldo-batch')->assertOk()
        ->assertJsonPath('data.0.ditahan', 20)->assertJsonPath('data.0.ditahanReservasi', 20)->assertJsonPath('data.0.tersedia', 30);
    expect(app(StokService::class)->tersedia('Depo Farmasi', $this->produk->id, 'Box', 'B-1'))->toBe(30);
    sbtAs($this->farmasi)->postJson('/api/saldo-batch/reservasi', [...$this->lot, 'jumlah' => 31, 'referensiTipe' => 'Resep', 'referensiKode' => 'R-2'])
        ->assertUnprocessable();

    sbtAs($this->farmasi)->getJson('/api/saldo-batch/reservasi')->assertOk()->assertJsonPath('meta.totalData', 1)
        ->assertJsonPath('data.0.nomorBatch', 'B-1')->assertJsonPath('data.0.produk.nama', 'Ambroxol 30 mg');

    sbtAs($this->farmasi)->postJson("/api/saldo-batch/reservasi/{$r['id']}/lepas", [])->assertUnprocessable()->assertJsonValidationErrors(['alasan']);
    sbtAs($this->farmasi)->postJson("/api/saldo-batch/reservasi/{$r['id']}/lepas", ['alasan' => 'Resep dibatalkan'])->assertOk()
        ->assertJsonPath('status', 'dilepas')->assertJsonPath('alasanLepas', 'Resep dibatalkan')->assertJsonPath('dilepasOleh', 'Farmasi_sbt');
    sbtAs($this->farmasi)->postJson("/api/saldo-batch/reservasi/{$r['id']}/lepas", ['alasan' => 'Resep dibatalkan'])->assertUnprocessable();
    expect(app(StokService::class)->tersedia('Depo Farmasi', $this->produk->id, 'Box', 'B-1'))->toBe(50);

    // Lot kedaluwarsa tidak bisa direservasi.
    sbtLedger(['gudang' => 'Depo Farmasi', 'drug_product_id' => $this->produk->id, 'satuan' => 'Box', 'nomor_batch' => 'OLD-1',
        'tanggal_kedaluwarsa' => today()->subDay()->toDateString(), 'jumlah' => 5]);
    sbtAs($this->farmasi)->postJson('/api/saldo-batch/reservasi', [...$this->lot, 'nomorBatch' => 'OLD-1', 'jumlah' => 1, 'referensiTipe' => 'Resep', 'referensiKode' => 'R-3'])
        ->assertUnprocessable()->assertJsonValidationErrors(['jumlah']);
});

it('ikut mengganti nama gudang pada data lot', function () {
    $admin = sbtUser(UserRole::Admin, 'admin_sbt');
    sbtAs($this->farmasi)->postJson('/api/saldo-batch/blokir', [...$this->lot, 'alasan' => 'Karantina mutu'])->assertOk();
    $gdf = Warehouse::query()->where('nama', 'Depo Farmasi')->first();

    sbtAs($admin)->putJson("/api/gudang/{$gdf->id}", ['kode' => $gdf->kode, 'nama' => 'Depo Farmasi Utama', 'tipe' => 'farmasi', 'lokasi' => 'Klinik'])->assertOk();

    expect(StockLot::query()->value('gudang'))->toBe('Depo Farmasi Utama');
    sbtAs($this->farmasi)->getJson('/api/saldo-batch')->assertOk()
        ->assertJsonPath('data.0.gudang', 'Depo Farmasi Utama')->assertJsonPath('data.0.kelayakan', 'diblokir');
});
