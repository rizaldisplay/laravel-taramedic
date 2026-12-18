<?php

use App\Actions\Approval\SaveApprovalFlow;
use App\Enums\UserRole;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\ProcurementRequest;
use App\Models\Supplier;
use App\Models\User;

/**
 * Permintaan Pengadaan (/api/permintaan-pengadaan/*): otorisasi per peran & pemilik, validasi item terhadap
 * Master Produk, dan sinkron status dengan Pusat Persetujuan (ajukan, setuju, kembalikan, ajukan ulang, tarik, tolak).
 */
function prqUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function prqAs(User $user)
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

function prqProduk(string $nama = 'Paracetamol 500 mg', array $o = []): DrugProduct
{
    static $n = 0;
    $n++;
    $p = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-P'.$n, 'name' => $nama, 'active_ingredient' => 'Paracetamol',
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet', ...$o,
    ]);
    DrugProductPackaging::create(['drug_product_id' => $p->id, 'satuan' => 'Box', 'kode' => 'BOX-'.$p->id, 'isi' => 100, 'is_active' => true]);

    return $p;
}

function prqBody(DrugProduct $p, array $o = []): array
{
    return [
        'gudang' => 'Gudang Farmasi Utama', 'dibutuhkanUntuk' => 'Instalasi Farmasi', 'prioritas' => 'tinggi',
        'dibutuhkanPada' => now()->addDays(3)->format('Y-m-d'), 'catatan' => 'Stok menipis',
        'items' => [['produkId' => $p->id, 'satuan' => 'box', 'jumlah' => 10]], ...$o,
    ];
}

beforeEach(function () {
    buatGudang();
    $this->admin = prqUser(UserRole::Admin, 'admin_pp');
    $this->farmasi = prqUser(UserRole::Farmasi, 'farmasi_pp');
    $this->pengadaan = prqUser(UserRole::Pengadaan, 'pengadaan_pp');
    $this->produk = prqProduk();
});

function prqFlow(User $admin): void
{
    app(SaveApprovalFlow::class)->handle(null, [
        'nama' => 'Alur Permintaan', 'jenisDokumen' => ['permintaan_pengadaan'],
        'tahapan' => [['nama' => 'Kepala Klinik', 'targets' => [['type' => 'peran', 'value' => 'admin']]]],
    ], $admin, true, true);
}

it('membatasi akses per peran dan per pemilik', function () {
    $this->getJson('/api/permintaan-pengadaan')->assertUnauthorized();

    $perawat = prqUser(UserRole::Perawat, 'perawat_pp');
    prqAs($perawat)->getJson('/api/permintaan-pengadaan')->assertForbidden();
    prqAs($perawat)->postJson('/api/permintaan-pengadaan', prqBody($this->produk))->assertForbidden();
    prqAs($perawat)->getJson('/api/permintaan-pengadaan/produk')->assertForbidden();

    $id = prqAs($this->farmasi)->postJson('/api/permintaan-pengadaan', prqBody($this->produk))->assertCreated()->json('id');

    // Pengguna lain (termasuk Superadmin) boleh melihat, tetapi tidak mengubah draf orang lain.
    prqAs($this->pengadaan)->getJson('/api/permintaan-pengadaan')->assertOk()
        ->assertJsonPath('data.0.bisaUbah', false)->assertJsonPath('bisaBuat', true);
    prqAs($this->pengadaan)->putJson("/api/permintaan-pengadaan/{$id}", prqBody($this->produk))->assertForbidden();
    prqAs($this->admin)->deleteJson("/api/permintaan-pengadaan/{$id}")->assertForbidden();
    prqAs($this->admin)->postJson("/api/permintaan-pengadaan/{$id}/ajukan")->assertForbidden();
});

it('memvalidasi isian dan item terhadap Master Produk', function () {
    $api = prqAs($this->farmasi);
    $api->postJson('/api/permintaan-pengadaan', [])->assertUnprocessable()
        ->assertJsonValidationErrors(['gudang', 'prioritas', 'items']);
    $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk, ['dibutuhkanPada' => now()->subDay()->format('Y-m-d'), 'prioritas' => 'darurat']))
        ->assertUnprocessable()->assertJsonValidationErrors(['dibutuhkanPada', 'prioritas']);
    $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk, ['items' => [['produkId' => $this->produk->id, 'satuan' => 'Botol', 'jumlah' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.satuan']);
    $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk, ['items' => [
        ['produkId' => $this->produk->id, 'satuan' => 'Box', 'jumlah' => 1], ['produkId' => $this->produk->id, 'satuan' => 'BOX', 'jumlah' => 2],
    ]]))->assertUnprocessable()->assertJsonValidationErrors(['items.1.produkId']);
    $nonaktif = prqProduk('Obat Lama', ['is_active' => false]);
    $api->postJson('/api/permintaan-pengadaan', prqBody($nonaktif))->assertUnprocessable()->assertJsonValidationErrors(['items.0.produkId']);
    $arsip = Supplier::create(['kode' => 'SUP-X', 'nama' => 'Arsip', 'jenis' => 'pbf', 'tempo_hari' => 30, 'is_active' => false]);
    $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk, ['pemasokId' => $arsip->id]))->assertUnprocessable()->assertJsonValidationErrors(['pemasokId']);

    expect(ProcurementRequest::count())->toBe(0);
});

it('membuat draf bernomor, mengubah, dan menghapus draf', function () {
    $api = prqAs($this->farmasi);
    $res = $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk))->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('statusLabel', 'Draf')
        ->assertJsonPath('items.0.satuan', 'Box')->assertJsonPath('items.0.diminta', 10)->assertJsonPath('items.0.satuanOpsi', ['Tablet', 'Box'])
        ->assertJsonPath('bisaAjukan', true)->assertJsonPath('riwayat.0.tipe', 'dibuat');
    expect($res->json('nomor'))->toMatch('/^PR-\d{8}-0001$/');
    $id = $res->json('id');

    // Keperluan & tanggal dibutuhkan opsional.
    $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk, ['dibutuhkanUntuk' => '', 'dibutuhkanPada' => null]))->assertCreated()
        ->assertJsonPath('dibutuhkanUntuk', null)->assertJsonPath('dibutuhkanPada', null);
    ProcurementRequest::query()->latest('id')->first()->delete();

    $lain = prqProduk('Amoxicillin 500 mg');
    $api->putJson("/api/permintaan-pengadaan/{$id}", prqBody($this->produk, [
        'prioritas' => 'urgent', 'items' => [['produkId' => $lain->id, 'satuan' => 'Tablet', 'jumlah' => 30]],
    ]))->assertOk()->assertJsonPath('prioritasLabel', 'Urgent')->assertJsonPath('jumlahItem', 1)
        ->assertJsonPath('items.0.namaItem', 'Amoxicillin 500 mg')->assertJsonPath('riwayat.0.tipe', 'diubah');

    $api->getJson('/api/permintaan-pengadaan?search=amoxi')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('ringkasan.draft', 1)->assertJsonPath('ringkasan.total', 1);
    $api->getJson('/api/permintaan-pengadaan?search=tidakada')->assertOk()->assertJsonCount(0, 'data');

    $api->deleteJson("/api/permintaan-pengadaan/{$id}")->assertOk();
    expect(ProcurementRequest::count())->toBe(0)
        ->and(AuditLog::where('action', 'procurement_request.delete')->exists())->toBeTrue();
});

it('menolak pengajuan bila belum ada alur persetujuan aktif', function () {
    $api = prqAs($this->farmasi);
    $api->getJson('/api/permintaan-pengadaan/opsi')->assertOk()->assertJsonPath('alurPersetujuanAktif', false);
    $id = $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk))->json('id');

    $api->postJson("/api/permintaan-pengadaan/{$id}/ajukan")->assertUnprocessable()->assertJsonValidationErrors(['jenisDokumen']);
    expect(ProcurementRequest::find($id)->status->value)->toBe('draft')->and(ApprovalRequest::count())->toBe(0);
});

it('mengikuti keputusan Pusat Persetujuan: kembalikan, ajukan ulang, setuju', function () {
    prqFlow($this->admin);
    $api = prqAs($this->farmasi);
    $id = $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk, ['ajukan' => true]))->assertCreated()
        ->assertJsonPath('status', 'menunggu_tinjauan')->assertJsonPath('bisaUbah', false)->assertJsonPath('bisaTarik', true)->json('id');

    $approval = ApprovalRequest::sole();
    expect($approval->jenis_dokumen->value)->toBe('permintaan_pengadaan')
        ->and($approval->tautan)->toStartWith('/permintaan-pengadaan?nomor=PR-')
        ->and($approval->subject_id)->toBe((int) $id);

    // Draf yang menunggu tidak bisa diubah.
    $api->putJson("/api/permintaan-pengadaan/{$id}", prqBody($this->produk))->assertUnprocessable()->assertJsonValidationErrors(['status']);

    prqAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'kembalikan', 'catatan' => 'Jumlah terlalu besar'])->assertOk();
    $api = prqAs($this->farmasi);
    $api->getJson("/api/permintaan-pengadaan?nomor={$approval->nomor_dokumen}")->assertOk()
        ->assertJsonPath('data.0.status', 'draft')->assertJsonPath('data.0.riwayat.0.tipe', 'dikembalikan')
        ->assertJsonPath('data.0.riwayat.0.catatan', 'Jumlah terlalu besar')->assertJsonPath('data.0.riwayat.0.aktor', 'Admin_pp');

    $api->putJson("/api/permintaan-pengadaan/{$id}", prqBody($this->produk, ['items' => [['produkId' => $this->produk->id, 'satuan' => 'Box', 'jumlah' => 4]]]))->assertOk();
    $api->postJson("/api/permintaan-pengadaan/{$id}/ajukan", ['catatan' => 'Sudah dikurangi'])->assertOk()
        ->assertJsonPath('status', 'menunggu_tinjauan')->assertJsonPath('riwayat.0.catatan', 'Sudah dikurangi');
    expect(ApprovalRequest::count())->toBe(1)->and($approval->fresh()->status->value)->toBe('menunggu')
        ->and($approval->fresh()->ringkasan)->toContain('4 Box');

    prqAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'setuju'])->assertOk();
    $pr = ProcurementRequest::find($id);
    expect($pr->status->value)->toBe('disetujui')->and($pr->diputuskan_at)->not->toBeNull();

    prqAs($this->farmasi)->deleteJson("/api/permintaan-pengadaan/{$id}")->assertUnprocessable();
});

it('menarik pengajuan lalu mengajukan baru, dan mencatat penolakan', function () {
    prqFlow($this->admin);
    $api = prqAs($this->farmasi);
    $id = $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk))->json('id');
    $api->postJson("/api/permintaan-pengadaan/{$id}/ajukan")->assertOk();
    $pertama = ApprovalRequest::sole();

    $api->postJson("/api/permintaan-pengadaan/{$id}/tarik", ['catatan' => 'Salah gudang'])->assertOk()
        ->assertJsonPath('status', 'draft')->assertJsonPath('riwayat.0.tipe', 'ditarik');
    expect($pertama->fresh()->status->value)->toBe('dibatalkan');
    $api->postJson("/api/permintaan-pengadaan/{$id}/tarik")->assertUnprocessable();

    $api->postJson("/api/permintaan-pengadaan/{$id}/ajukan")->assertOk();
    $kedua = ApprovalRequest::query()->latest('id')->first();
    expect($kedua->id)->not->toBe($pertama->id);

    prqAs($this->admin)->postJson("/api/approvals/{$kedua->id}/decide", ['keputusan' => 'tolak', 'catatan' => 'Anggaran habis'])->assertOk();
    prqAs($this->farmasi)->getJson('/api/permintaan-pengadaan?status=ditolak')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.riwayat.0.tipe', 'ditolak')->assertJsonPath('data.0.riwayat.0.catatan', 'Anggaran habis')
        ->assertJsonPath('data.0.bisaTarik', false)->assertJsonPath('ringkasan.ditolak', 1);
    expect(AuditLog::where('action', 'procurement_request.submit')->count())->toBe(2)
        ->and(AuditLog::where('action', 'procurement_request.withdraw')->count())->toBe(1);
});

it('menyelaraskan status bila pengajuan ditarik dari Kotak Persetujuan', function () {
    prqFlow($this->admin);
    $api = prqAs($this->pengadaan);
    $id = $api->postJson('/api/permintaan-pengadaan', prqBody($this->produk, ['ajukan' => true]))->json('id');
    $approval = ApprovalRequest::sole();

    $api->postJson("/api/approvals/{$approval->id}/cancel", ['catatan' => 'Dibatalkan dari kotak'])->assertOk();
    expect(ProcurementRequest::find($id)->status->value)->toBe('draft');

    $api->getJson('/api/permintaan-pengadaan/produk?search=para')->assertOk()->assertJsonPath('data.0.satuan', ['Tablet', 'Box']);
});
