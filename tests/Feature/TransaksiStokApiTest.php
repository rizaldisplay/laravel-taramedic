<?php

use App\Actions\Approval\SaveApprovalFlow;
use App\Enums\UserRole;
use App\Models\ApprovalRequest;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\StockDocument;
use App\Models\StockLedger;
use App\Models\User;
use App\Models\Warehouse;

/**
 * Transaksi Stok (/api/transaksi-stok/*): otorisasi, saldo awal, pengeluaran & transfer (posting langsung, batas tersedia,
 * lot diblokir), opname/koreksi (penyesuaian_stok) dan pemusnahan (pemusnahan_obat) lewat Pusat Persetujuan dengan
 * cadangan stok, mutasi, dan ganti nama gudang.
 */
function tsUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function tsAs(User $user)
{
    static $tokens = [];
    $kunci = $user->id.'|'.$user->password;
    $reset = function () {
        app()->forgetInstance('tymon.jwt');
        app()->forgetInstance('tymon.jwt.auth');
        app('auth')->forgetGuards();
    };
    $reset();
    // Login tanpa token sisa request lain: throttle login per user ikut menghitung request user itu.
    $tokens[$kunci] ??= test()->withHeaders(['Authorization' => ''])->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
    $reset();

    return test()->withToken($tokens[$kunci]);
}

function tsFlow(User $admin, string $jenis): void
{
    app(SaveApprovalFlow::class)->handle(null, [
        'nama' => 'Alur '.$jenis, 'jenisDokumen' => [$jenis],
        'tahapan' => [['nama' => 'Kepala Farmasi', 'targets' => [['type' => 'peran', 'value' => 'admin']]]],
    ], $admin, true, true);
}

function tsSaldo(string $gudang, string $batch = 'SA-1'): int
{
    return (int) StockLedger::query()->where('gudang', $gudang)->where('nomor_batch', $batch)->sum('jumlah');
}

beforeEach(function () {
    buatGudang('Depo Farmasi', 'Gudang Umum');
    $this->admin = tsUser(UserRole::Admin, 'admin_ts');
    $this->farmasi = tsUser(UserRole::Farmasi, 'farmasi_ts');
    $this->produk = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-TS', 'name' => 'Parasetamol 500 mg', 'active_ingredient' => 'Parasetamol',
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet',
    ]);
    DrugProductPackaging::create(['drug_product_id' => $this->produk->id, 'satuan' => 'Box', 'kode' => 'BOX-TS', 'isi' => 100, 'is_active' => true]);
    $this->alkes = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'ALK-TS', 'name' => 'Spuit 3 ml', 'active_ingredient' => '-',
        'dosage_form' => '-', 'routes' => [], 'kelas' => 'BMHP', 'satuan_dasar' => 'Pcs',
    ]);
    $this->baris = fn (array $o = []) => ['produkId' => $this->produk->id, 'satuan' => 'Box', 'nomorBatch' => 'SA-1', ...$o];
    $this->dok = fn (string $jenis, array $items, array $o = []) => [
        'jenis' => $jenis, 'area' => 'obat', 'gudang' => 'Depo Farmasi', 'tanggal' => now()->format('Y-m-d'), 'items' => $items, ...$o,
    ];

    // Saldo awal 20 Box batch SA-1 di Depo Farmasi (posting langsung).
    $this->saldoAwal = tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('saldo_awal', [($this->baris)([
        'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 20, 'hargaSatuan' => 15000,
    ])], ['proses' => true]))->assertCreated();
});

it('membatasi akses per peran dan per pembuat', function () {
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $this->withHeaders(['Authorization' => ''])->getJson('/api/transaksi-stok')->assertUnauthorized();
    tsAs(tsUser(UserRole::Perawat, 'perawat_ts'))->getJson('/api/transaksi-stok')->assertForbidden();
    tsAs(tsUser(UserRole::Kasir, 'kasir_ts'))->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['jumlah' => 1])]))->assertForbidden();

    $id = tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['jumlah' => 1])]))
        ->assertCreated()->assertJsonPath('bisaUbah', true)->json('id');
    $lain = tsAs(tsUser(UserRole::Pengadaan, 'pengadaan_ts'));
    $lain->getJson('/api/transaksi-stok')->assertOk()->assertJsonPath('data.0.bisaUbah', false)->assertJsonPath('bisaBuat', true);
    $lain->postJson("/api/transaksi-stok/{$id}/proses")->assertForbidden();
    $lain->deleteJson("/api/transaksi-stok/{$id}")->assertForbidden();
    // Pengelola boleh mengelola draft orang lain.
    tsAs($this->admin)->deleteJson("/api/transaksi-stok/{$id}")->assertOk();
});

it('memposting saldo awal dengan validasi produk, satuan, dan lot', function () {
    $this->saldoAwal->assertJsonPath('status', 'diposting')->assertJsonPath('jenisLabel', 'Saldo awal')
        ->assertJsonPath('items.0.hargaSatuan', 15000)->assertJsonPath('riwayat.0.tipe', 'diposting');
    expect($this->saldoAwal->json('nomor'))->toMatch('/^OB-\d{8}-0001$/')
        ->and(tsSaldo('Depo Farmasi'))->toBe(20);

    $exp = now()->addYear()->format('Y-m-d');
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('saldo_awal', [($this->baris)(['tanggalKedaluwarsa' => $exp, 'jumlah' => 5])]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.nomorBatch']); // lot sudah ada
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('saldo_awal', [($this->baris)(['nomorBatch' => 'X', 'satuan' => 'Strip', 'tanggalKedaluwarsa' => $exp, 'jumlah' => 5])]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.satuan']);
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('saldo_awal', [($this->baris)(['nomorBatch' => 'X', 'jumlah' => 5])]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.tanggalKedaluwarsa']);
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('saldo_awal', [['produkId' => $this->alkes->id, 'satuan' => 'Pcs', 'nomorBatch' => 'X', 'tanggalKedaluwarsa' => $exp, 'jumlah' => 5]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.produkId']); // BMHP di area obat
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('saldo_awal', [($this->baris)(['nomorBatch' => 'X', 'tanggalKedaluwarsa' => $exp, 'jumlah' => 5])], ['gudang' => 'Gudang Hilang']))
        ->assertUnprocessable()->assertJsonValidationErrors(['gudang']);

    // Satuan tidak peka huruf, disimpan dengan ejaan resmi; nilai unit lot muncul di Saldo & Batch.
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('saldo_awal', [($this->baris)(['nomorBatch' => 'SA-2', 'satuan' => 'box', 'tanggalKedaluwarsa' => $exp, 'jumlah' => 2])]))
        ->assertCreated()->assertJsonPath('items.0.satuan', 'Box')->assertJsonPath('status', 'draft');
    tsAs($this->farmasi)->getJson('/api/saldo-batch?search=SA-1')->assertOk()->assertJsonPath('data.0.nilaiUnit', 15000);
});

it('memposting pengeluaran dan transfer dalam batas stok tersedia', function () {
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['jumlah' => 21])]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['nomorBatch' => 'TIDAK-ADA', 'jumlah' => 1])]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.nomorBatch']);
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('transfer', [($this->baris)(['jumlah' => 1])], ['gudangTujuan' => 'depo farmasi']))
        ->assertUnprocessable()->assertJsonValidationErrors(['gudangTujuan']);

    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['jumlah' => 4])], ['proses' => true, 'catatan' => 'Pemakaian IGD']))
        ->assertCreated()->assertJsonPath('status', 'diposting');
    $tr = tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('transfer', [($this->baris)(['jumlah' => 6])], ['gudangTujuan' => 'Gudang Umum', 'proses' => true]))
        ->assertCreated()->assertJsonPath('gudangTujuan', 'Gudang Umum');
    expect(tsSaldo('Depo Farmasi'))->toBe(10)->and(tsSaldo('Gudang Umum'))->toBe(6);

    // Draft yang melebihi stok setelah stok berubah ditolak saat diposting (cek ulang dalam kunci).
    $draft = tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['jumlah' => 10])]))->assertCreated()->json('id');
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['jumlah' => 1])], ['proses' => true]))->assertCreated();
    tsAs($this->farmasi)->postJson("/api/transaksi-stok/{$draft}/proses")->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);

    // Lot diblokir tidak bisa dikeluarkan.
    tsAs($this->farmasi)->postJson('/api/saldo-batch/blokir', ['gudang' => 'Gudang Umum', 'produkId' => $this->produk->id, 'satuan' => 'Box', 'nomorBatch' => 'SA-1', 'alasan' => 'Karantina mutu'])->assertOk();
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['jumlah' => 1])], ['gudang' => 'Gudang Umum']))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.nomorBatch']);

    // Mutasi memuat nomor dokumen sumber.
    $mutasi = tsAs($this->farmasi)->getJson('/api/transaksi-stok/mutasi?area=obat&gudang=Gudang%20Umum')->assertOk();
    expect($mutasi->json('data.0.dokumen'))->toBe($tr->json('nomor'))
        ->and($mutasi->json('data.0.jenis'))->toBe('transfer_masuk')->and($mutasi->json('data.0.jumlah'))->toBe(6);
    expect($tr->json('nomor'))->toMatch('/^TR-/');

    // Lot untuk dipilih: hanya kelas area.
    tsAs($this->farmasi)->getJson('/api/transaksi-stok/lot?gudang=Depo%20Farmasi&area=obat')->assertOk()->assertJsonPath('data.0.bisaDikurangi', 9);
    tsAs($this->farmasi)->getJson('/api/transaksi-stok/lot?gudang=Depo%20Farmasi&area=alkes_bmhp')->assertOk()->assertJsonCount(0, 'data');
});

it('mengajukan opname ke Pusat Persetujuan dengan cadangan selisih kurang', function () {
    $id = tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('opname', [($this->baris)(['stokFisik' => 17])]))->assertCreated()
        ->assertJsonPath('items.0.stokSistem', 20)->assertJsonPath('items.0.jumlah', -3)->json('id');
    tsAs($this->farmasi)->getJson('/api/transaksi-stok/opsi')->assertOk()->assertJsonPath('jenis.3.value', 'opname')->assertJsonPath('jenis.3.alurAktif', false);
    tsAs($this->farmasi)->postJson("/api/transaksi-stok/{$id}/proses")->assertUnprocessable()->assertJsonValidationErrors(['jenisDokumen']);
    // Buat + ajukan sekaligus yang gagal tidak meninggalkan draft.
    $jumlahDok = StockDocument::count();
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('opname', [($this->baris)(['stokFisik' => 19])], ['proses' => true]))
        ->assertUnprocessable()->assertJsonValidationErrors(['jenisDokumen']);
    expect(StockDocument::count())->toBe($jumlahDok);

    tsFlow($this->admin, 'penyesuaian_stok');
    tsAs($this->farmasi)->postJson("/api/transaksi-stok/{$id}/proses", ['catatan' => 'Opname akhir bulan'])->assertOk()
        ->assertJsonPath('status', 'menunggu_persetujuan')->assertJsonPath('bisaTarik', true);
    $approval = ApprovalRequest::query()->latest('id')->firstOrFail();
    expect($approval->jenis_dokumen->value)->toBe('penyesuaian_stok')
        ->and($approval->tautan)->toContain('/persediaan-persetujuan-opname?nomor=');

    // Selisih kurang dicadangkan: tinggal 17 yang bisa dikeluarkan.
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['jumlah' => 18])]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);
    tsAs($this->farmasi)->getJson('/api/saldo-batch?search=SA-1')->assertJsonPath('data.0.ditahanDokumen', 3)->assertJsonPath('data.0.tersedia', 17);
    tsAs($this->farmasi)->getJson('/api/transaksi-stok?persetujuan=1&status=menunggu_persetujuan')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.persetujuan.id', (string) $approval->id)
        ->assertJsonPath('ringkasanPersetujuan.total', 1)->assertJsonPath('ringkasanPersetujuan.jenis.opname', 1)
        ->assertJsonPath('ringkasanPersetujuan.jenis.pemusnahan', 0)->assertJsonPath('ringkasanPersetujuan.area.obat', 1);
    tsAs($this->farmasi)->getJson('/api/transaksi-stok?persetujuan=1&status=menunggu_persetujuan&area=alkes_bmhp')
        ->assertJsonCount(0, 'data')->assertJsonPath('ringkasanPersetujuan.total', 0)->assertJsonPath('ringkasanPersetujuan.area.obat', 1);
    tsAs($this->farmasi)->getJson('/api/transaksi-stok')->assertJsonPath('ringkasanPersetujuan', null);

    // Stok berubah setelah diajukan: yang diterapkan tetap selisih snapshot.
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pengeluaran', [($this->baris)(['jumlah' => 2])], ['proses' => true]))->assertCreated();
    tsAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'setuju', 'catatan' => 'Sesuai berita acara'])->assertOk();
    expect(StockDocument::find($id)->status->value)->toBe('diposting')->and(tsSaldo('Depo Farmasi'))->toBe(15);
    tsAs($this->farmasi)->getJson('/api/transaksi-stok/mutasi?area=obat')->assertJsonPath('data.0.jenis', 'opname')->assertJsonPath('data.0.jumlah', -3);
});

it('menyinkronkan koreksi yang dikembalikan, diajukan ulang, ditarik, dan ditolak', function () {
    tsFlow($this->admin, 'penyesuaian_stok');
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('koreksi', [($this->baris)(['jumlah' => -2])]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.alasan']);
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('koreksi', [($this->baris)(['jumlah' => 0, 'alasan' => 'Salah hitung'])]))
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.jumlah']);
    $id = tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('koreksi', [($this->baris)(['jumlah' => -2, 'alasan' => 'Salah input penerimaan'])], ['proses' => true]))
        ->assertCreated()->assertJsonPath('status', 'menunggu_persetujuan')->json('id');
    $approval = ApprovalRequest::query()->latest('id')->firstOrFail();

    tsAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'kembalikan', 'catatan' => 'Lampirkan bukti'])->assertOk();
    expect(StockDocument::find($id)->status->value)->toBe('draft');
    tsAs($this->farmasi)->putJson("/api/transaksi-stok/{$id}", ['gudang' => 'Depo Farmasi', 'tanggal' => now()->format('Y-m-d'),
        'items' => [($this->baris)(['jumlah' => -1, 'alasan' => 'Salah input penerimaan'])]])->assertOk();
    tsAs($this->farmasi)->postJson("/api/transaksi-stok/{$id}/proses")->assertOk()->assertJsonPath('status', 'menunggu_persetujuan');
    expect(ApprovalRequest::count())->toBe(1);

    tsAs($this->farmasi)->postJson("/api/transaksi-stok/{$id}/tarik", ['catatan' => 'Dicek ulang'])->assertOk()->assertJsonPath('status', 'draft');
    tsAs($this->farmasi)->postJson("/api/transaksi-stok/{$id}/proses")->assertOk();
    $baru = ApprovalRequest::query()->latest('id')->firstOrFail();
    tsAs($this->admin)->postJson("/api/approvals/{$baru->id}/decide", ['keputusan' => 'tolak', 'catatan' => 'Tidak perlu'])->assertOk();
    expect(StockDocument::find($id)->status->value)->toBe('ditolak')->and(tsSaldo('Depo Farmasi'))->toBe(20);
    tsAs($this->farmasi)->deleteJson("/api/transaksi-stok/{$id}")->assertUnprocessable();
});

it('memusnahkan lot diblokir lewat persetujuan final', function () {
    tsFlow($this->admin, 'pemusnahan_obat');
    tsAs($this->farmasi)->postJson('/api/saldo-batch/blokir', ['gudang' => 'Depo Farmasi', 'produkId' => $this->produk->id, 'satuan' => 'Box', 'nomorBatch' => 'SA-1', 'alasan' => 'Kemasan rusak'])->assertOk();
    $id = tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('pemusnahan', [($this->baris)(['jumlah' => 5, 'alasan' => 'Rusak air'])], ['proses' => true]))
        ->assertCreated()->assertJsonPath('status', 'menunggu_persetujuan')->json('id');
    $approval = ApprovalRequest::query()->latest('id')->firstOrFail();
    expect(StockDocument::find($id)->nomor)->toMatch('/^DSP-/');

    tsAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'kembalikan', 'catatan' => 'x'])->assertUnprocessable();
    tsAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'setuju'])->assertOk();
    expect(tsSaldo('Depo Farmasi'))->toBe(15);
});

it('ikut memperbarui gudang tujuan dokumen saat gudang berganti nama', function () {
    tsAs($this->farmasi)->postJson('/api/transaksi-stok', ($this->dok)('transfer', [($this->baris)(['jumlah' => 1])], ['gudangTujuan' => 'Gudang Umum']))->assertCreated();
    $gu = Warehouse::query()->where('nama', 'Gudang Umum')->firstOrFail();
    tsAs($this->admin)->putJson("/api/gudang/{$gu->id}", ['kode' => $gu->kode, 'nama' => 'Gudang Logistik', 'tipe' => 'umum', 'lokasi' => 'Klinik'])->assertOk();
    expect(StockDocument::query()->where('gudang_tujuan', 'Gudang Logistik')->count())->toBe(1);
});
