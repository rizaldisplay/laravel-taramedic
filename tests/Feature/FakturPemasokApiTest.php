<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Models\User;

/**
 * Faktur Pemasok (/api/faktur-pemasok/*): otorisasi, batas tagih per baris GR (diterima - retur - faktur lain),
 * perhitungan nilai, posting, pembatalan, dan hapus draft. Pembayaran diuji di PembayaranPemasokApiTest.
 */
function fktUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function fktAs(User $user)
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
    $this->admin = fktUser(UserRole::Admin, 'admin_fkt');
    $this->pengadaan = fktUser(UserRole::Pengadaan, 'pengadaan_fkt');
    $this->pengadaan2 = fktUser(UserRole::Pengadaan, 'pengadaan2_fkt');
    $this->farmasi = fktUser(UserRole::Farmasi, 'farmasi_fkt');
    $produk = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-FKT', 'name' => 'Ambroxol 30 mg', 'active_ingredient' => 'Ambroxol',
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet',
    ]);
    DrugProductPackaging::create(['drug_product_id' => $produk->id, 'satuan' => 'Box', 'kode' => 'BOX-FKT', 'isi' => 100, 'is_active' => true]);
    $this->pemasok = Supplier::create(['kode' => 'SUP-FKT', 'nama' => 'PT Alkesindo', 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true]);

    // Penerimaan tanpa PO langsung diposting: 10 Box batch A-1 @98.000 dan 5 Box batch A-2 @98.000.
    $batch = fn (string $b, int $n) => ['produkId' => $produk->id, 'satuan' => 'Box', 'nomorBatch' => $b,
        'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => $n, 'hargaSatuan' => 98000];
    $gr = fktAs($this->farmasi)->postJson('/api/penerimaan-barang', [
        'pemasokId' => $this->pemasok->id, 'gudang' => 'Depo Farmasi', 'tanggalTerima' => now()->format('Y-m-d'), 'posting' => true,
        'items' => [$batch('A-1', 10), $batch('A-2', 5)],
    ])->assertCreated();
    $this->grId = $gr->json('id');
    [$this->itemA1, $this->itemA2] = [$gr->json('items.0.id'), $gr->json('items.1.id')];

    $this->body = fn (array $o = []) => [
        'penerimaanId' => $this->grId, 'nomorFaktur' => 'inv/alk/001', 'tanggalFaktur' => now()->format('Y-m-d'),
        'jatuhTempo' => now()->addDays(30)->format('Y-m-d'),
        'items' => [['penerimaanItemId' => $this->itemA1, 'jumlah' => 4, 'hargaSatuan' => 100000]], ...$o,
    ];
});

it('membatasi akses per peran dan per pembuat draft', function () {
    // Token & guard dari login di beforeEach masih tersimpan: bersihkan agar benar-benar tanpa login.
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $this->withoutToken()->getJson('/api/faktur-pemasok')->assertUnauthorized();
    fktAs($this->farmasi)->getJson('/api/faktur-pemasok')->assertForbidden();
    fktAs(fktUser(UserRole::Kasir, 'kasir_fkt'))->postJson('/api/faktur-pemasok', ($this->body)())->assertForbidden();
    fktAs($this->farmasi)->getJson('/api/faktur-pemasok/opsi')->assertForbidden();

    $api = fktAs($this->pengadaan);
    $api->getJson('/api/faktur-pemasok')->assertOk()->assertJsonPath('bisaBuat', true);
    $id = $api->postJson('/api/faktur-pemasok', ($this->body)())->assertCreated()
        ->assertJsonPath('bisaUbah', true)->assertJsonPath('bisaPosting', true)->json('id');

    // Pengadaan lain: boleh memposting, tidak boleh mengubah/menghapus draft orang lain.
    $lain = fktAs($this->pengadaan2);
    $lain->putJson("/api/faktur-pemasok/{$id}", ($this->body)())->assertForbidden();
    $lain->deleteJson("/api/faktur-pemasok/{$id}")->assertForbidden();
    $lain->getJson('/api/faktur-pemasok')->assertOk()->assertJsonPath('data.0.bisaUbah', false)->assertJsonPath('data.0.bisaPosting', true);

    // Superadmin boleh mengubah draft siapa pun.
    fktAs($this->admin)->putJson("/api/faktur-pemasok/{$id}", ($this->body)(['catatan' => 'Dicek admin']))->assertOk()
        ->assertJsonPath('catatan', 'Dicek admin');
});

it('menghitung nilai faktur dan menampilkan opsi penerimaan siap tagih', function () {
    $api = fktAs($this->pengadaan);
    $api->getJson('/api/faktur-pemasok/opsi')->assertOk()
        ->assertJsonPath('grSiap.0.id', $this->grId)->assertJsonPath('grSiap.0.pemasok.tempoHari', 30)
        ->assertJsonPath('grSiap.0.items.0.bisaDitagih', 10)->assertJsonPath('grSiap.0.items.0.hargaSatuan', 98000);

    $res = $api->postJson('/api/faktur-pemasok', ($this->body)([
        'diskon' => 20000, 'ppn' => 42900.5,
        'items' => [
            ['penerimaanItemId' => $this->itemA1, 'jumlah' => 4, 'hargaSatuan' => 100000],
            ['penerimaanItemId' => $this->itemA2, 'jumlah' => 1, 'hargaSatuan' => 0.1],
        ],
    ]))->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('nomorFaktur', 'INV/ALK/001')
        ->assertJsonPath('pemasok.nama', 'PT Alkesindo')->assertJsonPath('gudang', 'Depo Farmasi')
        ->assertJsonPath('items.0.nomorBatch', 'A-1')->assertJsonPath('items.0.satuan', 'Box')
        ->assertJsonPath('subtotal', 400000.1)->assertJsonPath('total', 422900.6)->assertJsonPath('sisa', 422900.6)
        ->assertJsonPath('riwayat.0.tipe', 'dibuat');
    expect($res->json('nomor'))->toMatch('/^FKT-\d{8}-0001$/');

    // Faktur tidak menyentuh stok.
    expect((int) StockLedger::query()->sum('jumlah'))->toBe(15);
});

it('memvalidasi isian, nomor faktur ganda, dan batas tagih', function () {
    $api = fktAs($this->pengadaan);
    $api->postJson('/api/faktur-pemasok', ['items' => []])->assertUnprocessable()
        ->assertJsonValidationErrors(['penerimaanId', 'nomorFaktur', 'tanggalFaktur', 'jatuhTempo', 'items']);
    $api->postJson('/api/faktur-pemasok', ($this->body)(['jatuhTempo' => now()->subDay()->format('Y-m-d')]))
        ->assertUnprocessable()->assertJsonValidationErrors(['jatuhTempo']);
    $api->postJson('/api/faktur-pemasok', ($this->body)(['items' => [['penerimaanItemId' => $this->itemA1, 'jumlah' => 11, 'hargaSatuan' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);
    $api->postJson('/api/faktur-pemasok', ($this->body)(['diskon' => 400001]))
        ->assertUnprocessable()->assertJsonValidationErrors(['diskon']);
    $api->postJson('/api/faktur-pemasok', ($this->body)(['items' => [
        ['penerimaanItemId' => $this->itemA1, 'jumlah' => 1, 'hargaSatuan' => 1],
        ['penerimaanItemId' => $this->itemA1, 'jumlah' => 1, 'hargaSatuan' => 1],
    ]]))->assertUnprocessable()->assertJsonValidationErrors(['items.1.penerimaanItemId']);

    // Penerimaan draft tidak bisa ditagih.
    $draftGr = fktAs($this->farmasi)->postJson('/api/penerimaan-barang', [
        'pemasokId' => $this->pemasok->id, 'gudang' => 'Depo Farmasi', 'tanggalTerima' => now()->format('Y-m-d'),
        'items' => [['produkId' => DrugProduct::value('id'), 'satuan' => 'Box', 'nomorBatch' => 'B-1',
            'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 1]],
    ])->json('id');
    $api = fktAs($this->pengadaan);
    $api->postJson('/api/faktur-pemasok', ($this->body)(['penerimaanId' => $draftGr]))
        ->assertUnprocessable()->assertJsonValidationErrors(['penerimaanId']);

    // Nomor faktur sama untuk pemasok yang sama ditolak (tidak peka huruf besar/kecil).
    $api->postJson('/api/faktur-pemasok', ($this->body)())->assertCreated();
    $api->postJson('/api/faktur-pemasok', ($this->body)(['nomorFaktur' => 'INV/ALK/001']))
        ->assertUnprocessable()->assertJsonValidationErrors(['nomorFaktur']);
});

it('memakai jatah tagih saat diposting dan menghormati retur', function () {
    $api = fktAs($this->pengadaan);

    // Dua draft sekaligus untuk baris yang sama: draft tidak memakai jatah.
    $a = $api->postJson('/api/faktur-pemasok', ($this->body)(['items' => [['penerimaanItemId' => $this->itemA1, 'jumlah' => 7, 'hargaSatuan' => 1000]]]))
        ->assertCreated()->json('id');
    $b = $api->postJson('/api/faktur-pemasok', ($this->body)(['nomorFaktur' => 'INV-002', 'items' => [['penerimaanItemId' => $this->itemA1, 'jumlah' => 5, 'hargaSatuan' => 1000]]]))
        ->assertCreated()->json('id');

    $api->postJson("/api/faktur-pemasok/{$a}/posting")->assertOk()
        ->assertJsonPath('status', 'belum_dibayar')->assertJsonPath('bisaPosting', false)->assertJsonPath('bisaBayar', true);
    // Sisa A-1 tinggal 3: draft kedua (5) ditolak saat posting.
    $api->postJson("/api/faktur-pemasok/{$b}/posting")->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);
    $api->getJson('/api/faktur-pemasok/opsi')->assertOk()->assertJsonPath('grSiap.0.items.0.bisaDitagih', 3);

    // Retur yang menunggu/disetujui mengurangi jatah tagih.
    SupplierReturn::create(['nomor' => 'RTR-T-1', 'goods_receipt_id' => $this->grId, 'supplier_id' => $this->pemasok->id,
        'gudang' => 'Depo Farmasi', 'status' => 'disetujui'])
        ->items()->create(['goods_receipt_item_id' => $this->itemA1, 'drug_product_id' => DrugProduct::value('id'), 'satuan' => 'Box',
            'nomor_batch' => 'A-1', 'jumlah' => 2, 'alasan' => 'Rusak']);
    $api->getJson('/api/faktur-pemasok/opsi')->assertOk()->assertJsonPath('grSiap.0.items.0.bisaDitagih', 1);
    $api->putJson("/api/faktur-pemasok/{$b}", ($this->body)(['nomorFaktur' => 'INV-002', 'items' => [['penerimaanItemId' => $this->itemA1, 'jumlah' => 2, 'hargaSatuan' => 1000]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);

    // Faktur diposting tidak bisa diubah atau dihapus.
    $api->putJson("/api/faktur-pemasok/{$a}", ($this->body)())->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $api->deleteJson("/api/faktur-pemasok/{$a}")->assertUnprocessable()->assertJsonValidationErrors(['status']);
});

it('membatalkan faktur tanpa pembayaran, melepas jatah, dan menghapus draft', function () {
    $api = fktAs($this->pengadaan);
    $id = $api->postJson('/api/faktur-pemasok', ($this->body)(['posting' => true, 'items' => [['penerimaanItemId' => $this->itemA1, 'jumlah' => 10, 'hargaSatuan' => 1000]]]))
        ->assertCreated()->assertJsonPath('bisaBatalkan', true)->json('id');

    $api->postJson("/api/faktur-pemasok/{$id}/batalkan", ['alasan' => ''])->assertUnprocessable()->assertJsonValidationErrors(['alasan']);
    fktAs($this->pengadaan2)->postJson("/api/faktur-pemasok/{$id}/batalkan", ['alasan' => 'Salah faktur'])->assertForbidden();
    $api = fktAs($this->pengadaan);
    $api->postJson("/api/faktur-pemasok/{$id}/batalkan", ['alasan' => 'Faktur ganda dari pemasok'])->assertOk()
        ->assertJsonPath('status', 'dibatalkan')->assertJsonPath('sisa', 0)->assertJsonPath('alasanBatal', 'Faktur ganda dari pemasok');

    // Jatah dan nomor faktur bebas dipakai lagi.
    $baru = $api->postJson('/api/faktur-pemasok', ($this->body)(['items' => [['penerimaanItemId' => $this->itemA1, 'jumlah' => 10, 'hargaSatuan' => 1000]]]))
        ->assertCreated()->json('id');
    $api->deleteJson("/api/faktur-pemasok/{$baru}")->assertOk();
    expect(SupplierInvoice::count())->toBe(1)
        ->and(AuditLog::where('action', 'supplier_invoice.delete')->exists())->toBeTrue();
});
