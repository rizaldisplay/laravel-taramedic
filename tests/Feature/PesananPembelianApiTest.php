<?php

use App\Actions\Approval\SaveApprovalFlow;
use App\Enums\UserRole;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\ProcurementRequest;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;

/**
 * Pesanan Pembelian (/api/pesanan-pembelian/*): otorisasi, perhitungan nilai di server, harga dari mapping,
 * sinkron Pusat Persetujuan (jenis purchase_order), PO dari Permintaan Pengadaan, dan tutup PO.
 */
function pobUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function pobAs(User $user)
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

function pobProduk(string $nama = 'Ambroxol 30 mg', array $o = []): DrugProduct
{
    static $n = 0;
    $n++;
    $p = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-Q'.$n, 'name' => $nama, 'active_ingredient' => 'Ambroxol',
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet', ...$o,
    ]);
    DrugProductPackaging::create(['drug_product_id' => $p->id, 'satuan' => 'Box', 'kode' => 'BOXQ-'.$p->id, 'isi' => 100, 'is_active' => true]);

    return $p;
}

function pobFlow(User $admin, string $jenis = 'purchase_order'): void
{
    app(SaveApprovalFlow::class)->handle(null, [
        'nama' => 'Alur '.$jenis, 'jenisDokumen' => [$jenis],
        'tahapan' => [['nama' => 'Kepala Klinik', 'targets' => [['type' => 'peran', 'value' => 'admin']]]],
    ], $admin, true, true);
}

beforeEach(function () {
    buatGudang();
    $this->admin = pobUser(UserRole::Admin, 'admin_po');
    $this->pengadaan = pobUser(UserRole::Pengadaan, 'pengadaan_po');
    $this->farmasi = pobUser(UserRole::Farmasi, 'farmasi_po');
    $this->produk = pobProduk();
    $this->pemasok = Supplier::create(['kode' => 'SUP-PO1', 'nama' => 'PT Alkesindo', 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true]);
    $this->body = fn (array $o = []) => [
        'pemasokId' => $this->pemasok->id, 'gudang' => 'Depo Farmasi', 'tanggalDiharapkan' => now()->addDays(5)->format('Y-m-d'),
        'diskon' => 5000, 'ppn' => 11000.5,
        'items' => [['produkId' => $this->produk->id, 'satuan' => 'box', 'hargaSatuan' => 125000.25, 'jumlah' => 4]], ...$o,
    ];
});

it('membatasi akses per peran dan per pemilik', function () {
    $this->getJson('/api/pesanan-pembelian')->assertUnauthorized();

    $farmasi = pobAs($this->farmasi);
    $farmasi->getJson('/api/pesanan-pembelian')->assertOk()->assertJsonPath('bisaBuat', false);
    $farmasi->postJson('/api/pesanan-pembelian', ($this->body)())->assertForbidden();
    $farmasi->getJson('/api/pesanan-pembelian/opsi')->assertForbidden();
    pobAs(pobUser(UserRole::Perawat, 'perawat_po'))->getJson('/api/pesanan-pembelian')->assertForbidden();

    $id = pobAs($this->pengadaan)->postJson('/api/pesanan-pembelian', ($this->body)())->assertCreated()->json('id');
    pobAs($this->admin)->putJson("/api/pesanan-pembelian/{$id}", ($this->body)())->assertForbidden();
    pobAs($this->admin)->postJson("/api/pesanan-pembelian/{$id}/ajukan")->assertForbidden();
    pobAs($this->admin)->getJson('/api/pesanan-pembelian')->assertOk()->assertJsonPath('data.0.bisaUbah', false);
});

it('menghitung nilai PO di server dan memvalidasi isian', function () {
    $api = pobAs($this->pengadaan);
    $api->postJson('/api/pesanan-pembelian', [])->assertUnprocessable()
        ->assertJsonValidationErrors(['pemasokId', 'gudang', 'diskon', 'ppn', 'items']);
    $api->postJson('/api/pesanan-pembelian', ($this->body)(['diskon' => 10_000_000]))->assertUnprocessable()->assertJsonValidationErrors(['diskon']);
    $api->postJson('/api/pesanan-pembelian', ($this->body)(['items' => [['produkId' => $this->produk->id, 'satuan' => 'Botol', 'hargaSatuan' => 1, 'jumlah' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.satuan']);
    $api->postJson('/api/pesanan-pembelian', ($this->body)(['items' => [['produkId' => $this->produk->id, 'satuan' => 'Box', 'hargaSatuan' => 1.234, 'jumlah' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.hargaSatuan']);
    $arsip = Supplier::create(['kode' => 'SUP-X2', 'nama' => 'Arsip', 'jenis' => 'pbf', 'tempo_hari' => 30, 'is_active' => false]);
    $api->postJson('/api/pesanan-pembelian', ($this->body)(['pemasokId' => $arsip->id]))->assertUnprocessable()->assertJsonValidationErrors(['pemasokId']);

    $res = $api->postJson('/api/pesanan-pembelian', ($this->body)())->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('items.0.satuan', 'Box')
        ->assertJsonPath('subtotal', 500001)->assertJsonPath('diskon', 5000)
        ->assertJsonPath('ppn', 11000.5)->assertJsonPath('total', 506001.5)
        ->assertJsonPath('pemasok.nama', 'PT Alkesindo')->assertJsonPath('riwayat.0.tipe', 'dibuat');
    expect($res->json('nomor'))->toMatch('/^PO-\d{8}-0001$/');

    $id = $res->json('id');
    $api->putJson("/api/pesanan-pembelian/{$id}", ($this->body)(['diskon' => 0, 'ppn' => 0, 'items' => [
        ['produkId' => $this->produk->id, 'satuan' => 'Tablet', 'hargaSatuan' => 1500, 'jumlah' => 100],
    ]]))->assertOk()->assertJsonPath('total', 150000)->assertJsonPath('riwayat.0.tipe', 'diubah');

    $api->getJson('/api/pesanan-pembelian?search=alkes')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('ringkasan.draft', 1);
    $api->deleteJson("/api/pesanan-pembelian/{$id}")->assertOk();
    expect(PurchaseOrder::count())->toBe(0);
});

it('mengisi harga dari mapping pemasok pada pencarian produk', function () {
    SupplierProduct::create(['supplier_id' => $this->pemasok->id, 'drug_product_id' => $this->produk->id, 'satuan' => 'Box', 'harga_beli' => 98000, 'moq' => 1, 'is_active' => true]);

    pobAs($this->pengadaan)->getJson("/api/pesanan-pembelian/produk?search=ambro&pemasokId={$this->pemasok->id}")->assertOk()
        ->assertJsonPath('data.0.satuan', ['Tablet', 'Box'])->assertJsonPath('data.0.harga.Box', 98000);
});

it('mengikuti Pusat Persetujuan lalu bisa ditutup', function () {
    pobFlow($this->admin);
    $api = pobAs($this->pengadaan);
    $api->postJson('/api/pesanan-pembelian/'.'999/ajukan')->assertNotFound();
    $id = $api->postJson('/api/pesanan-pembelian', ($this->body)(['ajukan' => true]))->assertCreated()
        ->assertJsonPath('status', 'diajukan')->assertJsonPath('bisaTarik', true)->json('id');
    $approval = ApprovalRequest::sole();
    expect($approval->jenis_dokumen->value)->toBe('purchase_order')->and($approval->tautan)->toStartWith('/pesanan-pembelian?nomor=PO-');

    // Belum disetujui: tidak bisa ditutup.
    $api->postJson("/api/pesanan-pembelian/{$id}/tutup", ['alasan' => 'Batal'])->assertUnprocessable();

    pobAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'kembalikan', 'catatan' => 'Harga terlalu tinggi'])->assertOk();
    expect(PurchaseOrder::find($id)->status->value)->toBe('draft');
    pobAs($this->pengadaan)->postJson("/api/pesanan-pembelian/{$id}/ajukan", ['catatan' => 'Sudah nego'])->assertOk()->assertJsonPath('status', 'diajukan');
    expect(ApprovalRequest::count())->toBe(1);

    pobAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'setuju'])->assertOk();
    $farmasi = pobAs($this->farmasi);
    $farmasi->getJson('/api/pesanan-pembelian?status=disetujui')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.riwayat.0.tipe', 'disetujui')->assertJsonPath('data.0.bisaTutup', false);
    $farmasi->postJson("/api/pesanan-pembelian/{$id}/tutup", ['alasan' => 'Batal'])->assertForbidden();

    $admin = pobAs($this->admin);
    $admin->postJson("/api/pesanan-pembelian/{$id}/tutup", [])->assertUnprocessable()->assertJsonValidationErrors(['alasan']);
    $admin->postJson("/api/pesanan-pembelian/{$id}/tutup", ['alasan' => 'Pemasok tidak sanggup kirim'])->assertOk()
        ->assertJsonPath('status', 'ditutup')->assertJsonPath('alasanTutup', 'Pemasok tidak sanggup kirim');
    expect(AuditLog::where('action', 'purchase_order.close')->exists())->toBeTrue();
});

it('membuat PO dari permintaan yang disetujui dan melepasnya bila PO ditolak', function () {
    pobFlow($this->admin, 'permintaan_pengadaan');
    pobFlow($this->admin);
    $prId = pobAs($this->farmasi)->postJson('/api/permintaan-pengadaan', [
        'gudang' => 'Depo Farmasi', 'prioritas' => 'normal', 'ajukan' => true,
        'items' => [['produkId' => $this->produk->id, 'satuan' => 'Box', 'jumlah' => 4]],
    ])->assertCreated()->json('id');

    // Belum disetujui: tidak bisa dibuatkan PO.
    pobAs($this->pengadaan)->postJson('/api/pesanan-pembelian', ($this->body)(['permintaanId' => $prId]))
        ->assertUnprocessable()->assertJsonValidationErrors(['permintaanId']);

    $prApproval = ApprovalRequest::sole();
    pobAs($this->admin)->postJson("/api/approvals/{$prApproval->id}/decide", ['keputusan' => 'setuju'])->assertOk();

    $api = pobAs($this->pengadaan);
    $api->getJson('/api/pesanan-pembelian/opsi')->assertOk()->assertJsonPath('permintaanSiap.0.id', (string) $prId)
        ->assertJsonPath('permintaanSiap.0.items.0.jumlah', 4);
    $poId = $api->postJson('/api/pesanan-pembelian', ($this->body)(['permintaanId' => $prId, 'ajukan' => true]))->assertCreated()
        ->assertJsonPath('permintaan.id', (string) $prId)->json('id');
    expect(ProcurementRequest::find($prId)->status->value)->toBe('dikonversi_po');
    $api->postJson('/api/pesanan-pembelian', ($this->body)(['permintaanId' => $prId]))->assertUnprocessable();
    $api->getJson('/api/pesanan-pembelian/opsi')->assertOk()->assertJsonCount(0, 'permintaanSiap');

    $poApproval = ApprovalRequest::query()->where('subject_id', $poId)->where('jenis_dokumen', 'purchase_order')->sole();
    pobAs($this->admin)->postJson("/api/approvals/{$poApproval->id}/decide", ['keputusan' => 'tolak', 'catatan' => 'Anggaran habis'])->assertOk();

    expect(PurchaseOrder::find($poId)->status->value)->toBe('ditolak')
        ->and(ProcurementRequest::find($prId)->status->value)->toBe('disetujui');
    pobAs($this->farmasi)->getJson('/api/permintaan-pengadaan')->assertOk()
        ->assertJsonPath('data.0.riwayat.0.tipe', 'po_batal')->assertJsonPath('data.0.pesanan.statusLabel', 'Ditolak')
        ->assertJsonPath('bisaBuatPo', false);
});

it('mengembalikan permintaan bila draf PO dihapus', function () {
    $pr = ProcurementRequest::create(['nomor' => 'PR-X-1', 'gudang' => 'Depo', 'prioritas' => 'normal', 'status' => 'disetujui', 'created_by' => $this->farmasi->id]);
    $api = pobAs($this->pengadaan);
    $poId = $api->postJson('/api/pesanan-pembelian', ($this->body)(['permintaanId' => $pr->id]))->assertCreated()->json('id');
    expect($pr->fresh()->status->value)->toBe('dikonversi_po');

    $api->deleteJson("/api/pesanan-pembelian/{$poId}")->assertOk();
    expect($pr->fresh()->status->value)->toBe('disetujui')
        ->and($pr->logs()->pluck('aksi')->map->value->all())->toBe(['jadi_po', 'po_batal']);
});
