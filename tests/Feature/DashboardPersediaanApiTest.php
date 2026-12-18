<?php

use App\Enums\UserRole;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\MedicalAsset;
use App\Models\StockLedger;
use App\Models\StockLot;
use App\Models\User;

/**
 * Dashboard Persediaan (GET /api/dashboard-persediaan): otorisasi, ringkasan produk/nilai stok, stok menipis
 * (satuan dasar), lot kedaluwarsa/segera/diblokir, dokumen menunggu persetujuan, alat reusable, aktivitas terbaru.
 */
function dbpUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function dbpAs(User $user)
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
    $this->farmasi = dbpUser(UserRole::Farmasi, 'farmasi_dbp');
    $produk = fn (string $kode, string $nama, string $kelas, string $dasar, array $o = []) => DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => $kode, 'name' => $nama, 'active_ingredient' => '-', 'dosage_form' => '-',
        'routes' => [], 'kelas' => $kelas, 'satuan_dasar' => $dasar, ...$o,
    ]);
    $this->obat = $produk('OBT-D1', 'Parasetamol 500 mg', 'Obat', 'Tablet', ['stok_minimum' => 1000]);
    DrugProductPackaging::create(['drug_product_id' => $this->obat->id, 'satuan' => 'Box', 'kode' => 'BOX-D1', 'isi' => 100, 'is_active' => true]);
    $this->spuit = $produk('BMH-D1', 'Spuit 3 ml', 'BMHP', 'Pcs', ['stok_minimum' => 5]);
    $produk('OBT-D2', 'Amoksisilin 500 mg', 'Obat', 'Kapsul');               // aktif, tanpa saldo
    $produk('OBT-D3', 'Produk Lama', 'Obat', 'Tablet', ['is_active' => false]);

    $body = fn (string $area, int $produkId, string $satuan, string $batch, int $jumlah, ?int $harga, string $ed) => [
        'jenis' => 'saldo_awal', 'area' => $area, 'gudang' => 'Depo Farmasi', 'tanggal' => now()->format('Y-m-d'), 'proses' => true,
        'items' => [['produkId' => $produkId, 'satuan' => $satuan, 'nomorBatch' => $batch, 'tanggalKedaluwarsa' => $ed, 'jumlah' => $jumlah, 'hargaSatuan' => $harga]],
    ];
    // Parasetamol 5 Box (= 500 Tablet < minimum 1000) @ 20.000, ED 30 hari lagi.
    dbpAs($this->farmasi)->postJson('/api/transaksi-stok', $body('obat', $this->obat->id, 'Box', 'PCT-1', 5, 20000, now()->addDays(30)->format('Y-m-d')))->assertCreated();
    // Spuit 10 Pcs tanpa harga, ED 2 tahun lagi (tidak menipis).
    dbpAs($this->farmasi)->postJson('/api/transaksi-stok', $body('alkes_bmhp', $this->spuit->id, 'Pcs', 'SP-1', 10, null, now()->addYears(2)->format('Y-m-d')))->assertCreated();
    // Lot lama yang sudah kedaluwarsa dan diblokir (ditulis langsung ke buku stok).
    StockLedger::create(['gudang' => 'Gudang Umum', 'drug_product_id' => $this->obat->id, 'satuan' => 'Tablet', 'nomor_batch' => 'PCT-0',
        'tanggal_kedaluwarsa' => now()->subDays(3)->format('Y-m-d'), 'jumlah' => 40, 'jenis' => 'saldo_awal', 'sumber_type' => 'manual', 'sumber_id' => 0]);
    StockLot::create(['gudang' => 'Gudang Umum', 'drug_product_id' => $this->obat->id, 'satuan' => 'Tablet', 'nomor_batch' => 'PCT-0',
        'is_blocked' => true, 'alasan_blokir' => 'Kedaluwarsa']);

    MedicalAsset::create(['kode' => 'AST-0001', 'nama' => 'Tensimeter', 'lokasi' => 'Poli Umum', 'status' => 'tersedia',
        'kalibrasi_berikutnya' => now()->subDay()->format('Y-m-d')]);
    MedicalAsset::create(['kode' => 'AST-0002', 'nama' => 'Timbangan', 'lokasi' => 'Poli Umum', 'status' => 'tersedia',
        'kalibrasi_berikutnya' => now()->addDays(10)->format('Y-m-d')]);
});

it('membatasi akses per peran', function () {
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $this->withHeaders(['Authorization' => ''])->getJson('/api/dashboard-persediaan')->assertUnauthorized();
    dbpAs(dbpUser(UserRole::Kasir, 'kasir_dbp'))->getJson('/api/dashboard-persediaan')->assertForbidden();
    dbpAs(dbpUser(UserRole::Perawat, 'perawat_dbp'))->getJson('/api/dashboard-persediaan')->assertForbidden();
    dbpAs(dbpUser(UserRole::Pengadaan, 'pengadaan_dbp'))->getJson('/api/dashboard-persediaan')->assertOk()
        ->assertJsonPath('bisaLihatTransaksi', true);
});

it('meringkas stok, peringatan, persetujuan, alat, dan aktivitas', function () {
    $res = dbpAs($this->farmasi)->getJson('/api/dashboard-persediaan')->assertOk();

    expect($res->json('ringkasan'))->toMatchArray([
        'totalProduk' => 3, 'produkTersedia' => 2, 'lotTanpaHarga' => 2, 'stokMenipis' => 1, 'jumlahLot' => 3,
    ])->and((float) $res->json('ringkasan.nilaiStok'))->toBe(100000.0);

    // Saldo agregat 500 + 40 Tablet = 540 < 1000.
    expect($res->json('stokMenipis'))->toHaveCount(1)
        ->and($res->json('stokMenipis.0'))->toMatchArray(['kode' => 'OBT-D1', 'saldo' => 540, 'stokMinimum' => 1000, 'satuanDasar' => 'Tablet']);

    expect($res->json('lot'))->toMatchArray(['kedaluwarsa' => 1, 'segeraKedaluwarsa' => 1, 'diblokir' => 1, 'hariSegera' => 90])
        ->and($res->json('lotKedaluwarsa.0'))->toMatchArray(['nomorBatch' => 'PCT-0', 'sisaHari' => -3, 'diblokir' => true, 'fisik' => 40])
        ->and($res->json('lotKedaluwarsa.1'))->toMatchArray(['nomorBatch' => 'PCT-1', 'sisaHari' => 30, 'diblokir' => false]);

    expect($res->json('persetujuan.menunggu'))->toBe(0)
        ->and($res->json('alat'))->toMatchArray(['total' => 2, 'kalibrasiJatuhTempo' => 2, 'kalibrasiLewat' => 1]);

    // Aktivitas terbaru lebih dulu, dengan saldo lot sesudah mutasi.
    dbpAs($this->farmasi)->postJson('/api/transaksi-stok', [
        'jenis' => 'pengeluaran', 'area' => 'obat', 'gudang' => 'Depo Farmasi', 'tanggal' => now()->format('Y-m-d'), 'proses' => true,
        'items' => [['produkId' => $this->obat->id, 'satuan' => 'Box', 'nomorBatch' => 'PCT-1', 'jumlah' => 2]],
    ])->assertCreated();
    $akt = dbpAs($this->farmasi)->getJson('/api/dashboard-persediaan')->assertOk()->json('aktivitas');
    expect($akt[0])->toMatchArray(['jumlah' => -2, 'saldoAkhir' => 3, 'jenis' => 'pengeluaran'])
        ->and($akt[0]['dokumen'])->toStartWith('OUT-')
        ->and(collect($akt)->firstWhere('nomorBatch', 'PCT-1')['saldoAkhir'])->toBe(3)
        ->and(collect($akt)->where('nomorBatch', 'PCT-1')->last()['saldoAkhir'])->toBe(5);
});
