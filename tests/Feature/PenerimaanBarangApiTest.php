<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\User;

/**
 * Penerimaan Barang (/api/penerimaan-barang/*): otorisasi, penerimaan dari PO (sisa pesanan, status PO),
 * pembelian tanpa PO, posting ke buku besar persediaan, batal draft, dan Riwayat Penerimaan di PO.
 */
function grbUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function grbAs(User $user)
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

function grbProduk(string $nama): DrugProduct
{
    static $n = 0;
    $n++;
    $p = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-GR'.$n, 'name' => $nama, 'active_ingredient' => $nama,
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet',
    ]);
    DrugProductPackaging::create(['drug_product_id' => $p->id, 'satuan' => 'Box', 'kode' => 'BOXGR-'.$p->id, 'isi' => 100, 'is_active' => true]);

    return $p;
}

/** PO yang sudah disetujui (status diatur langsung; alur persetujuan diuji di PesananPembelianApiTest). */
function grbPo(Supplier $pemasok, User $pembuat, array $items, string $status = 'disetujui'): PurchaseOrder
{
    static $n = 0;
    $n++;
    $po = PurchaseOrder::create([
        'nomor' => 'PO-TEST-'.$n, 'supplier_id' => $pemasok->id, 'gudang' => 'Depo Farmasi', 'status' => $status,
        'subtotal' => 0, 'diskon' => 0, 'ppn' => 0, 'total' => 0, 'created_by' => $pembuat->id, 'diputuskan_at' => now(),
    ]);
    foreach ($items as [$produk, $satuan, $harga, $jumlah]) {
        $po->items()->create(['drug_product_id' => $produk->id, 'satuan' => $satuan, 'harga_satuan' => $harga, 'jumlah_dipesan' => $jumlah]);
    }

    return $po->load('items');
}

beforeEach(function () {
    buatGudang();
    $this->admin = grbUser(UserRole::Admin, 'admin_gr');
    $this->pengadaan = grbUser(UserRole::Pengadaan, 'pengadaan_gr');
    $this->farmasi = grbUser(UserRole::Farmasi, 'farmasi_gr');
    $this->ambroxol = grbProduk('Ambroxol 30 mg');
    $this->amlodipin = grbProduk('Amlodipine 5 mg');
    $this->pemasok = Supplier::create(['kode' => 'SUP-GR1', 'nama' => 'PT Alkesindo', 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true]);
    $this->po = grbPo($this->pemasok, $this->pengadaan, [
        [$this->ambroxol, 'Box', 98000, 10],
        [$this->amlodipin, 'Tablet', 500, 100],
    ]);
    $this->batch = fn (string $poItemId, int $jumlah, string $batch = 'bch-001') => [
        'poItemId' => $poItemId, 'nomorBatch' => $batch, 'tanggalKedaluwarsa' => now()->addYears(2)->format('Y-m-d'), 'jumlah' => $jumlah,
    ];
    $this->body = fn (array $o = []) => [
        'poId' => $this->po->id, 'gudang' => 'Depo Farmasi', 'tanggalTerima' => now()->format('Y-m-d'), 'nomorSuratJalan' => 'SJ-778',
        'items' => [($this->batch)((string) $this->po->items[0]->id, 4)], ...$o,
    ];
});

it('membatasi akses per peran dan per pembuat draft', function () {
    $this->getJson('/api/penerimaan-barang')->assertUnauthorized();
    grbAs(grbUser(UserRole::Perawat, 'perawat_gr'))->getJson('/api/penerimaan-barang')->assertForbidden();
    grbAs(grbUser(UserRole::Kasir, 'kasir_gr'))->postJson('/api/penerimaan-barang', ($this->body)())->assertForbidden();

    $farmasi = grbAs($this->farmasi);
    $farmasi->getJson('/api/penerimaan-barang')->assertOk()->assertJsonPath('bisaBuat', true);
    $id = $farmasi->postJson('/api/penerimaan-barang', ($this->body)())->assertCreated()
        ->assertJsonPath('bisaUbah', true)->assertJsonPath('bisaPosting', true)->json('id');

    // Pengadaan bukan pembuat: boleh memposting, tidak boleh mengubah/membatalkan.
    $pengadaan = grbAs($this->pengadaan);
    $pengadaan->putJson("/api/penerimaan-barang/{$id}", ($this->body)())->assertForbidden();
    $pengadaan->postJson("/api/penerimaan-barang/{$id}/batalkan", ['alasan' => 'Salah input'])->assertForbidden();
    $pengadaan->getJson('/api/penerimaan-barang')->assertOk()->assertJsonPath('data.0.bisaUbah', false)->assertJsonPath('data.0.bisaPosting', true);

    // Superadmin boleh mengubah draft siapa pun.
    grbAs($this->admin)->putJson("/api/penerimaan-barang/{$id}", ($this->body)(['catatan' => 'Dicek admin']))->assertOk()
        ->assertJsonPath('catatan', 'Dicek admin');
});

it('menerima barang dari PO sebagian lalu penuh dan menambah stok', function () {
    [$itemAmb, $itemAml] = [$this->po->items[0], $this->po->items[1]];
    $api = grbAs($this->farmasi);

    $res = $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [
        ($this->batch)((string) $itemAmb->id, 4, 'bch-a1'),
        ($this->batch)((string) $itemAmb->id, 2, 'BCH-A2'),
    ]]))->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('sumber', 'po')->assertJsonPath('pesanan.nomor', $this->po->nomor)
        ->assertJsonPath('pemasok.nama', 'PT Alkesindo')->assertJsonPath('items.0.satuan', 'Box')
        ->assertJsonPath('items.0.nomorBatch', 'BCH-A1')->assertJsonPath('items.0.hargaSatuan', 98000)
        ->assertJsonPath('jumlahItem', 2)->assertJsonPath('totalNilai', 588000);
    expect($res->json('nomor'))->toMatch('/^GR-\d{8}-0001$/');
    expect(StockLedger::count())->toBe(0);

    // Posting: stok bertambah per batch, PO menjadi diterima sebagian.
    $grbId = $res->json('id');
    $api->postJson("/api/penerimaan-barang/{$grbId}/posting")->assertOk()
        ->assertJsonPath('status', 'diposting')->assertJsonPath('bisaPosting', false)->assertJsonPath('dipostingOleh', 'Farmasi_gr');
    expect((int) StockLedger::where('drug_product_id', $this->ambroxol->id)->sum('jumlah'))->toBe(6)
        ->and(StockLedger::where('nomor_batch', 'BCH-A2')->value('gudang'))->toBe('Depo Farmasi')
        ->and($itemAmb->fresh()->jumlah_diterima)->toBe(6)
        ->and($this->po->fresh()->status->value)->toBe('diterima_sebagian');
    $api->postJson("/api/penerimaan-barang/{$grbId}/posting")->assertUnprocessable()->assertJsonValidationErrors(['status']);

    // Sisa ambroxol = 4 Box: lebih dari itu ditolak.
    $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [($this->batch)((string) $itemAmb->id, 5)]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);

    // Sisanya langsung diposting dari form: PO menjadi diterima penuh.
    $api->postJson('/api/penerimaan-barang', ($this->body)(['posting' => true, 'items' => [
        ($this->batch)((string) $itemAmb->id, 4, 'BCH-A3'),
        ($this->batch)((string) $itemAml->id, 100, 'BCH-L1'),
    ]]))->assertCreated()->assertJsonPath('status', 'diposting');
    expect($this->po->fresh()->status->value)->toBe('diterima_penuh')
        ->and((int) StockLedger::sum('jumlah'))->toBe(110)
        ->and(AuditLog::where('action', 'goods_receipt.post')->count())->toBe(2);

    // PO diterima penuh tidak bisa diterima lagi dan muncul di Riwayat Penerimaan PO.
    $api->postJson('/api/penerimaan-barang', ($this->body)())->assertUnprocessable()->assertJsonValidationErrors(['poId']);
    grbAs($this->pengadaan)->getJson('/api/pesanan-pembelian?nomor='.$this->po->nomor)->assertOk()
        ->assertJsonCount(2, 'data.0.riwayatPenerimaan')->assertJsonPath('data.0.riwayat.0.tipe', 'diterima')
        ->assertJsonPath('data.0.items.0.diterima', 10)->assertJsonPath('data.0.bisaTerima', false);
});

it('menghitung ulang sisa PO saat posting bila ada beberapa draft', function () {
    $item = (string) $this->po->items[0]->id;
    $api = grbAs($this->farmasi);
    $a = $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [($this->batch)($item, 7, 'B1')]]))->assertCreated()->json('id');
    $b = $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [($this->batch)($item, 7, 'B2')]]))->assertCreated()->json('id');

    $api->postJson("/api/penerimaan-barang/{$a}/posting")->assertOk();
    $api->postJson("/api/penerimaan-barang/{$b}/posting")->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);
    expect(GoodsReceipt::find($b)->status->value)->toBe('draft')
        ->and((int) StockLedger::sum('jumlah'))->toBe(7);
});

it('menolak PO yang belum disetujui atau sudah ditutup dan item dari PO lain', function () {
    $draf = grbPo($this->pemasok, $this->pengadaan, [[$this->ambroxol, 'Box', 1, 1]], 'diajukan');
    $api = grbAs($this->farmasi);
    $api->postJson('/api/penerimaan-barang', ($this->body)(['poId' => $draf->id, 'items' => [($this->batch)((string) $draf->items[0]->id, 1)]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['poId']);
    $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [($this->batch)((string) $draf->items[0]->id, 1)]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.poItemId']);

    // Draft dibuat, lalu PO ditutup sebelum posting.
    $id = $api->postJson('/api/penerimaan-barang', ($this->body)())->assertCreated()->json('id');
    grbAs($this->admin)->postJson("/api/pesanan-pembelian/{$this->po->id}/tutup", ['alasan' => 'Pemasok berhenti'])->assertOk();
    $api->postJson("/api/penerimaan-barang/{$id}/posting")->assertUnprocessable()->assertJsonValidationErrors(['poId']);
    expect(StockLedger::count())->toBe(0);
});

it('memvalidasi isian batch', function () {
    $item = (string) $this->po->items[0]->id;
    $api = grbAs($this->farmasi);
    $api->postJson('/api/penerimaan-barang', ['poId' => $this->po->id])->assertUnprocessable()
        ->assertJsonValidationErrors(['gudang', 'tanggalTerima', 'items']);
    $api->postJson('/api/penerimaan-barang', ($this->body)(['tanggalTerima' => now()->addDay()->format('Y-m-d')]))
        ->assertUnprocessable()->assertJsonValidationErrors(['tanggalTerima']);
    $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [[...($this->batch)($item, 1), 'tanggalKedaluwarsa' => now()->format('Y-m-d')]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.tanggalKedaluwarsa']);
    $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [[...($this->batch)($item, 1), 'hargaSatuan' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.hargaSatuan']);
    $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [[...($this->batch)($item, 1), 'nomorBatch' => '<b>x</b>']]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.nomorBatch']);
    $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [($this->batch)($item, 1, 'B1'), ($this->batch)($item, 1, 'b1')]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.1.nomorBatch']);
});

it('mencatat pembelian langsung tanpa PO', function () {
    $api = grbAs($this->farmasi);
    $body = fn (array $o = []) => [
        'pemasokId' => $this->pemasok->id, 'gudang' => 'Gudang Umum', 'tanggalTerima' => now()->format('Y-m-d'),
        'items' => [['produkId' => $this->amlodipin->id, 'satuan' => 'box', 'nomorBatch' => 'L-77',
            'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 3, 'hargaSatuan' => 45000.5]], ...$o,
    ];

    $api->postJson('/api/penerimaan-barang', $body(['pemasokId' => null]))->assertUnprocessable()->assertJsonValidationErrors(['pemasokId']);
    $api->postJson('/api/penerimaan-barang', $body(['items' => [['poItemId' => 1, 'produkId' => $this->amlodipin->id, 'satuan' => 'Box',
        'nomorBatch' => 'X', 'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.poItemId']);
    $api->postJson('/api/penerimaan-barang', $body(['items' => [['produkId' => $this->amlodipin->id, 'satuan' => 'Botol', 'nomorBatch' => 'X',
        'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.satuan']);
    $arsip = Supplier::create(['kode' => 'SUP-GRX', 'nama' => 'Arsip', 'jenis' => 'pbf', 'tempo_hari' => 30, 'is_active' => false]);
    $api->postJson('/api/penerimaan-barang', $body(['pemasokId' => $arsip->id]))->assertUnprocessable()->assertJsonValidationErrors(['pemasokId']);

    $id = $api->postJson('/api/penerimaan-barang', $body())->assertCreated()
        ->assertJsonPath('sumber', 'tanpa_po')->assertJsonPath('pesanan', null)->assertJsonPath('items.0.satuan', 'Box')
        ->assertJsonPath('totalNilai', 135001.5)->json('id');
    $api->postJson("/api/penerimaan-barang/{$id}/posting")->assertOk();
    expect((int) StockLedger::where('gudang', 'Gudang Umum')->sum('jumlah'))->toBe(3);

    $api->getJson('/api/penerimaan-barang?sumber=tanpa_po')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('ringkasan.semua', 1)->assertJsonPath('ringkasan.tanpa_po', 1)->assertJsonPath('ringkasan.diposting', 1);
    $api->getJson('/api/penerimaan-barang?sumber=po')->assertOk()->assertJsonCount(0, 'data');
    $api->getJson('/api/penerimaan-barang/produk?search=amlo')->assertOk()->assertJsonPath('data.0.satuan', ['Tablet', 'Box']);
});

it('membatalkan draft dengan alasan dan menolak perubahan setelah posting', function () {
    $api = grbAs($this->farmasi);
    $id = $api->postJson('/api/penerimaan-barang', ($this->body)())->assertCreated()->json('id');

    $api->postJson("/api/penerimaan-barang/{$id}/batalkan", [])->assertUnprocessable()->assertJsonValidationErrors(['alasan']);
    $api->postJson("/api/penerimaan-barang/{$id}/batalkan", ['alasan' => 'Barang dikembalikan kurir'])->assertOk()
        ->assertJsonPath('status', 'dibatalkan')->assertJsonPath('alasanBatal', 'Barang dikembalikan kurir')->assertJsonPath('bisaUbah', false);
    $api->postJson("/api/penerimaan-barang/{$id}/posting")->assertUnprocessable();

    $id2 = $api->postJson('/api/penerimaan-barang', ($this->body)(['posting' => true]))->assertCreated()->json('id');
    $api->putJson("/api/penerimaan-barang/{$id2}", ($this->body)())->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $api->postJson("/api/penerimaan-barang/{$id2}/batalkan", ['alasan' => 'Coba batal'])->assertUnprocessable();

    // Sumber PO tidak bisa diganti lewat ubah draft.
    $id3 = $api->postJson('/api/penerimaan-barang', ($this->body)(['items' => [($this->batch)((string) $this->po->items[1]->id, 1)]]))->assertCreated()->json('id');
    $lain = grbPo($this->pemasok, $this->pengadaan, [[$this->ambroxol, 'Box', 1, 5]]);
    $api->putJson("/api/penerimaan-barang/{$id3}", ($this->body)(['poId' => $lain->id, 'items' => [($this->batch)((string) $lain->items[0]->id, 1)]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['poId']);
    $api->getJson('/api/penerimaan-barang/opsi')->assertOk()->assertJsonCount(2, 'poSiap');
});
