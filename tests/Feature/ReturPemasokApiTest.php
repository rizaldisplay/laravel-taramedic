<?php

use App\Actions\Approval\SaveApprovalFlow;
use App\Enums\UserRole;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\User;

/**
 * Retur Pemasok (/api/retur-pemasok/*): otorisasi, batas jumlah (diterima & stok batch), cadangan stok saat diajukan,
 * sinkron Pusat Persetujuan (jenis retur_pemasok), dan pengurangan stok saat disetujui.
 */
function rtrUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function rtrAs(User $user)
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

function rtrFlow(User $admin): void
{
    app(SaveApprovalFlow::class)->handle(null, [
        'nama' => 'Alur retur', 'jenisDokumen' => ['retur_pemasok'],
        'tahapan' => [['nama' => 'Kepala Farmasi', 'targets' => [['type' => 'peran', 'value' => 'admin']]]],
    ], $admin, true, true);
}

function rtrSaldo(): int
{
    return (int) StockLedger::query()->sum('jumlah');
}

beforeEach(function () {
    buatGudang();
    $this->admin = rtrUser(UserRole::Admin, 'admin_rtr');
    $this->pengadaan = rtrUser(UserRole::Pengadaan, 'pengadaan_rtr');
    $this->farmasi = rtrUser(UserRole::Farmasi, 'farmasi_rtr');
    $this->produk = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-RTR', 'name' => 'Ambroxol 30 mg', 'active_ingredient' => 'Ambroxol',
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet',
    ]);
    DrugProductPackaging::create(['drug_product_id' => $this->produk->id, 'satuan' => 'Box', 'kode' => 'BOX-RTR', 'isi' => 100, 'is_active' => true]);
    $this->pemasok = Supplier::create(['kode' => 'SUP-RTR', 'nama' => 'PT Alkesindo', 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true]);

    // Penerimaan tanpa PO yang langsung diposting: 10 Box batch A-1.
    $gr = rtrAs($this->farmasi)->postJson('/api/penerimaan-barang', [
        'pemasokId' => $this->pemasok->id, 'gudang' => 'Depo Farmasi', 'tanggalTerima' => now()->format('Y-m-d'), 'posting' => true,
        'items' => [['produkId' => $this->produk->id, 'satuan' => 'Box', 'nomorBatch' => 'A-1',
            'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 10]],
    ])->assertCreated();
    $this->grId = $gr->json('id');
    $this->grItemId = $gr->json('items.0.id');
    $this->body = fn (array $o = []) => [
        'penerimaanId' => $this->grId,
        'items' => [['penerimaanItemId' => $this->grItemId, 'jumlah' => 3, 'alasan' => 'Kemasan penyok']], ...$o,
    ];
});

it('membatasi akses per peran dan per pembuat', function () {
    $this->getJson('/api/retur-pemasok')->assertUnauthorized();
    rtrAs(rtrUser(UserRole::Perawat, 'perawat_rtr'))->getJson('/api/retur-pemasok')->assertForbidden();
    rtrAs(rtrUser(UserRole::Kasir, 'kasir_rtr'))->postJson('/api/retur-pemasok', ($this->body)())->assertForbidden();

    $id = rtrAs($this->farmasi)->postJson('/api/retur-pemasok', ($this->body)())->assertCreated()
        ->assertJsonPath('bisaUbah', true)->json('id');
    $lain = rtrAs($this->pengadaan);
    $lain->getJson('/api/retur-pemasok')->assertOk()->assertJsonPath('data.0.bisaUbah', false)->assertJsonPath('bisaBuat', true);
    $lain->putJson("/api/retur-pemasok/{$id}", ($this->body)())->assertForbidden();
    $lain->postJson("/api/retur-pemasok/{$id}/ajukan")->assertForbidden();
    $lain->deleteJson("/api/retur-pemasok/{$id}")->assertForbidden();
});

it('memvalidasi isian dan batas jumlah retur', function () {
    $api = rtrAs($this->farmasi);
    $api->postJson('/api/retur-pemasok', [])->assertUnprocessable()->assertJsonValidationErrors(['penerimaanId', 'items']);
    $api->postJson('/api/retur-pemasok', ($this->body)(['items' => [['penerimaanItemId' => $this->grItemId, 'jumlah' => 1, 'alasan' => '']]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.alasan']);
    $api->postJson('/api/retur-pemasok', ($this->body)(['items' => [['penerimaanItemId' => $this->grItemId, 'jumlah' => 11, 'alasan' => 'Rusak']]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);
    $api->postJson('/api/retur-pemasok', ($this->body)(['items' => [
        ['penerimaanItemId' => $this->grItemId, 'jumlah' => 1, 'alasan' => 'Rusak'],
        ['penerimaanItemId' => $this->grItemId, 'jumlah' => 1, 'alasan' => 'Rusak'],
    ]]))->assertUnprocessable()->assertJsonValidationErrors(['items.1.penerimaanItemId']);
    $api->postJson('/api/retur-pemasok', ($this->body)(['items' => [['penerimaanItemId' => 999999, 'jumlah' => 1, 'alasan' => 'Rusak']]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.penerimaanItemId']);

    // Draft penerimaan (belum diposting) tidak bisa diretur.
    $draft = $api->postJson('/api/penerimaan-barang', [
        'pemasokId' => $this->pemasok->id, 'gudang' => 'Depo Farmasi', 'tanggalTerima' => now()->format('Y-m-d'),
        'items' => [['produkId' => $this->produk->id, 'satuan' => 'Box', 'nomorBatch' => 'B-1',
            'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 5]],
    ])->assertCreated();
    $api->postJson('/api/retur-pemasok', ['penerimaanId' => $draft->json('id'), 'items' => [
        ['penerimaanItemId' => $draft->json('items.0.id'), 'jumlah' => 1, 'alasan' => 'Rusak'],
    ]])->assertUnprocessable()->assertJsonValidationErrors(['penerimaanId']);

    $res = $api->postJson('/api/retur-pemasok', ($this->body)(['catatan' => 'Ambil kurir besok']))->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('pemasok.nama', 'PT Alkesindo')->assertJsonPath('gudang', 'Depo Farmasi')
        ->assertJsonPath('items.0.nomorBatch', 'A-1')->assertJsonPath('items.0.satuan', 'Box')->assertJsonPath('riwayat.0.tipe', 'dibuat');
    expect($res->json('nomor'))->toMatch('/^RTR-\d{8}-0001$/');

    $api->getJson('/api/retur-pemasok/opsi')->assertOk()->assertJsonCount(1, 'grSiap')
        ->assertJsonPath('grSiap.0.items.0.bisaDiretur', 10)->assertJsonPath('alurPersetujuanAktif', false);
});

it('mencadangkan stok saat diajukan dan mengurangi stok saat disetujui', function () {
    rtrFlow($this->admin);
    $api = rtrAs($this->farmasi);
    $id = $api->postJson('/api/retur-pemasok', ($this->body)(['ajukan' => true, 'items' => [
        ['penerimaanItemId' => $this->grItemId, 'jumlah' => 6, 'alasan' => 'Kemasan penyok'],
    ]]))->assertCreated()->assertJsonPath('status', 'menunggu_persetujuan')->assertJsonPath('bisaTarik', true)->json('id');

    $approval = ApprovalRequest::sole();
    expect($approval->jenis_dokumen->value)->toBe('retur_pemasok')
        ->and($approval->tautan)->toStartWith('/retur-pemasok?nomor=RTR-')
        ->and(rtrSaldo())->toBe(10);

    // 6 dicadangkan: sisa yang bisa diretur hanya 4.
    $api->getJson('/api/retur-pemasok/opsi')->assertOk()->assertJsonPath('grSiap.0.items.0.bisaDiretur', 4);
    $api->postJson('/api/retur-pemasok', ($this->body)(['items' => [['penerimaanItemId' => $this->grItemId, 'jumlah' => 5, 'alasan' => 'Rusak']]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);

    rtrAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'setuju', 'catatan' => 'Silakan kirim balik'])->assertOk();
    expect(SupplierReturn::find($id)->status->value)->toBe('disetujui')
        ->and(rtrSaldo())->toBe(4)
        ->and(StockLedger::where('jenis', 'retur_pemasok')->value('jumlah'))->toBe(-6)
        ->and(AuditLog::where('action', 'supplier_return.approved')->exists())->toBeTrue();

    $api->getJson('/api/retur-pemasok?status=disetujui')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.riwayat.0.tipe', 'disetujui')->assertJsonPath('data.0.bisaTarik', false)
        ->assertJsonPath('ringkasan.disetujui', 1);
});

it('mengembalikan ke draft bila dikembalikan atau ditarik, dan tidak mengubah stok bila ditolak', function () {
    rtrFlow($this->admin);
    $api = rtrAs($this->farmasi);
    $id = $api->postJson('/api/retur-pemasok', ($this->body)(['ajukan' => true]))->assertCreated()->json('id');
    $approval = ApprovalRequest::sole();

    rtrAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'kembalikan', 'catatan' => 'Lengkapi foto'])->assertOk();
    expect(SupplierReturn::find($id)->status->value)->toBe('draft');
    rtrAs($this->farmasi)->putJson("/api/retur-pemasok/{$id}", ($this->body)(['catatan' => 'Foto terlampir']))->assertOk();
    rtrAs($this->farmasi)->postJson("/api/retur-pemasok/{$id}/ajukan", ['catatan' => 'Sudah dilengkapi'])->assertOk()
        ->assertJsonPath('status', 'menunggu_persetujuan');
    expect(ApprovalRequest::count())->toBe(1);

    rtrAs($this->farmasi)->postJson("/api/retur-pemasok/{$id}/tarik")->assertOk()->assertJsonPath('status', 'draft');
    rtrAs($this->farmasi)->postJson("/api/retur-pemasok/{$id}/ajukan")->assertOk();
    $baru = ApprovalRequest::query()->latest('id')->first();
    rtrAs($this->admin)->postJson("/api/approvals/{$baru->id}/decide", ['keputusan' => 'tolak', 'catatan' => 'Tidak sesuai kontrak'])->assertOk();

    expect(SupplierReturn::find($id)->status->value)->toBe('ditolak')
        ->and(rtrSaldo())->toBe(10);
    rtrAs($this->farmasi)->deleteJson("/api/retur-pemasok/{$id}")->assertUnprocessable();
    rtrAs($this->farmasi)->getJson('/api/retur-pemasok/opsi')->assertOk()->assertJsonPath('grSiap.0.items.0.bisaDiretur', 10);
});

it('menolak pengajuan tanpa alur aktif dan menghapus draft', function () {
    $api = rtrAs($this->farmasi);
    $id = $api->postJson('/api/retur-pemasok', ($this->body)())->assertCreated()->json('id');
    $api->postJson("/api/retur-pemasok/{$id}/ajukan")->assertUnprocessable();
    expect(SupplierReturn::find($id)->status->value)->toBe('draft');

    $api->deleteJson("/api/retur-pemasok/{$id}")->assertOk();
    expect(SupplierReturn::count())->toBe(0);
});
