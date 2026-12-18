<?php

use App\Actions\Approval\SaveApprovalFlow;
use App\Enums\UserRole;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoicePayment;
use App\Models\User;

/**
 * Pembayaran Pemasok (/api/pembayaran-pemasok/*): otorisasi, batas alokasi per faktur (sisa - cadangan pembayaran
 * lain), cadangan saat diajukan, sinkron Pusat Persetujuan (jenis pembayaran_pemasok), dan penerapan ke faktur.
 */
function payUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

function payAs(User $user)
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

function payFlow(User $admin): void
{
    app(SaveApprovalFlow::class)->handle(null, [
        'nama' => 'Alur pembayaran', 'jenisDokumen' => ['pembayaran_pemasok'],
        'tahapan' => [['nama' => 'Direktur', 'targets' => [['type' => 'peran', 'value' => 'admin']]]],
    ], $admin, true, true);
}

beforeEach(function () {
    buatGudang();
    $this->admin = payUser(UserRole::Admin, 'admin_pay');
    $this->pengadaan = payUser(UserRole::Pengadaan, 'pengadaan_pay');
    $this->pengadaan2 = payUser(UserRole::Pengadaan, 'pengadaan2_pay');
    $farmasi = payUser(UserRole::Farmasi, 'farmasi_pay');
    $produk = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-PAY', 'name' => 'Ambroxol 30 mg', 'active_ingredient' => 'Ambroxol',
        'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet',
    ]);
    DrugProductPackaging::create(['drug_product_id' => $produk->id, 'satuan' => 'Box', 'kode' => 'BOX-PAY', 'isi' => 100, 'is_active' => true]);
    $this->pemasok = Supplier::create(['kode' => 'SUP-PAY', 'nama' => 'PT Alkesindo', 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true]);
    $lain = Supplier::create(['kode' => 'SUP-PAY2', 'nama' => 'PT Lain', 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true]);

    // Satu GR per pemasok (10 Box), lalu faktur diposting: F1 Rp 400.000 & F2 Rp 100.000 (Alkesindo), F3 (pemasok lain).
    $gr = function (Supplier $s) use ($farmasi, $produk) {
        return payAs($farmasi)->postJson('/api/penerimaan-barang', [
            'pemasokId' => $s->id, 'gudang' => 'Depo Farmasi', 'tanggalTerima' => now()->format('Y-m-d'), 'posting' => true,
            'items' => [['produkId' => $produk->id, 'satuan' => 'Box', 'nomorBatch' => 'A-'.$s->id,
                'tanggalKedaluwarsa' => now()->addYear()->format('Y-m-d'), 'jumlah' => 10, 'hargaSatuan' => 100000]],
        ])->assertCreated()->json();
    };
    $grA = $gr($this->pemasok);
    $grB = $gr($lain);
    $faktur = fn (array $g, string $nomor, int $qty) => payAs($this->pengadaan)->postJson('/api/faktur-pemasok', [
        'penerimaanId' => $g['id'], 'nomorFaktur' => $nomor, 'tanggalFaktur' => now()->format('Y-m-d'),
        'jatuhTempo' => now()->addDays(30)->format('Y-m-d'), 'posting' => true,
        'items' => [['penerimaanItemId' => $g['items'][0]['id'], 'jumlah' => $qty, 'hargaSatuan' => 100000]],
    ])->assertCreated()->json('id');
    $this->f1 = $faktur($grA, 'INV-1', 4);
    $this->f2 = $faktur($grA, 'INV-2', 1);
    $this->f3 = $faktur($grB, 'INV-3', 1);

    $this->body = fn (array $o = []) => [
        'pemasokId' => $this->pemasok->id, 'tanggalBayar' => now()->format('Y-m-d'), 'metode' => 'transfer', 'referensi' => 'TRF-01',
        'alokasi' => [['fakturId' => $this->f1, 'jumlah' => 150000]], ...$o,
    ];
});

it('membatasi akses per peran dan per pembuat', function () {
    payAs(payUser(UserRole::Farmasi, 'farmasi2_pay'))->getJson('/api/pembayaran-pemasok')->assertForbidden();
    payAs(payUser(UserRole::Kasir, 'kasir_pay'))->postJson('/api/pembayaran-pemasok', ($this->body)())->assertForbidden();

    $api = payAs($this->pengadaan);
    $api->getJson('/api/pembayaran-pemasok')->assertOk()->assertJsonPath('bisaBuat', true);
    $id = $api->postJson('/api/pembayaran-pemasok', ($this->body)())->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('bisaAjukan', true)->json('id');

    $lain = payAs($this->pengadaan2);
    $lain->putJson("/api/pembayaran-pemasok/{$id}", ($this->body)())->assertForbidden();
    $lain->postJson("/api/pembayaran-pemasok/{$id}/ajukan")->assertForbidden();
    $lain->postJson("/api/pembayaran-pemasok/{$id}/batalkan")->assertForbidden();
});

it('menampilkan opsi faktur terbuka dan memvalidasi alokasi', function () {
    $api = payAs($this->pengadaan);
    $opsi = $api->getJson('/api/pembayaran-pemasok/opsi')->assertOk()
        ->assertJsonPath('alurPersetujuanAktif', false)->assertJsonPath('metodeBayar.3.label', 'Virtual Account')
        ->json('pemasok');
    $alk = collect($opsi)->firstWhere('nama', 'PT Alkesindo');
    expect($alk['faktur'])->toHaveCount(2)->and($alk['faktur'][0]['bisaDialokasikan'])->toEqual(400000);

    $api->postJson('/api/pembayaran-pemasok', ['alokasi' => []])->assertUnprocessable()
        ->assertJsonValidationErrors(['pemasokId', 'tanggalBayar', 'metode', 'alokasi']);
    // Melebihi sisa faktur.
    $api->postJson('/api/pembayaran-pemasok', ($this->body)(['alokasi' => [['fakturId' => $this->f1, 'jumlah' => 400000.01]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['alokasi.0.jumlah']);
    // Faktur pemasok lain.
    $api->postJson('/api/pembayaran-pemasok', ($this->body)(['alokasi' => [['fakturId' => $this->f3, 'jumlah' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['alokasi.0.fakturId']);
    // Faktur sama dua kali.
    $api->postJson('/api/pembayaran-pemasok', ($this->body)(['alokasi' => [['fakturId' => $this->f1, 'jumlah' => 1], ['fakturId' => $this->f1, 'jumlah' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['alokasi']);

    $api->postJson('/api/pembayaran-pemasok', ($this->body)(['alokasi' => [
        ['fakturId' => $this->f1, 'jumlah' => 150000], ['fakturId' => $this->f2, 'jumlah' => 100000],
    ]]))->assertCreated()->assertJsonPath('total', 250000)->assertJsonPath('alokasi.1.nomorFaktur', 'INV-2')
        ->assertJsonPath('metodeLabel', 'Transfer Bank');
    expect(SupplierInvoice::find($this->f1)->dibayar)->toBe('0.00');
});

it('menolak pengajuan tanpa alur aktif', function () {
    $api = payAs($this->pengadaan);
    $id = $api->postJson('/api/pembayaran-pemasok', ($this->body)())->assertCreated()->json('id');
    $api->postJson("/api/pembayaran-pemasok/{$id}/ajukan")->assertUnprocessable();
    $api->getJson('/api/pembayaran-pemasok')->assertOk()->assertJsonPath('data.0.status', 'draft');
});

it('mencadangkan saat diajukan lalu menerapkan ke faktur saat disetujui', function () {
    payFlow($this->admin);
    $api = payAs($this->pengadaan);
    $id = $api->postJson('/api/pembayaran-pemasok', ($this->body)(['ajukan' => true, 'alokasi' => [
        ['fakturId' => $this->f1, 'jumlah' => 150000], ['fakturId' => $this->f2, 'jumlah' => 100000],
    ]]))->assertCreated()->assertJsonPath('status', 'menunggu_persetujuan')->assertJsonPath('bisaTarik', true)->json('id');

    $approval = ApprovalRequest::sole();
    expect($approval->jenis_dokumen->value)->toBe('pembayaran_pemasok')
        ->and($approval->tautan)->toStartWith('/pembayaran?nomor=PAY-');

    // Nominal dicadangkan: sisa F1 yang bisa dialokasikan pembayaran lain tinggal 250.000.
    $api->postJson('/api/pembayaran-pemasok', ($this->body)(['alokasi' => [['fakturId' => $this->f1, 'jumlah' => 250000.01]]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['alokasi.0.jumlah']);
    $api->getJson('/api/faktur-pemasok')->assertOk();
    $f1 = collect(payAs($this->pengadaan)->getJson('/api/faktur-pemasok')->json('data'))->firstWhere('id', $this->f1);
    expect($f1['diproses'])->toEqual(150000)->and($f1['bisaBatalkan'])->toBeFalse();
    // Faktur yang sedang diproses pembayarannya tidak bisa dibatalkan.
    payAs($this->pengadaan)->postJson("/api/faktur-pemasok/{$this->f1}/batalkan", ['alasan' => 'Salah faktur'])
        ->assertUnprocessable()->assertJsonValidationErrors(['status']);

    payAs($this->admin)->postJson("/api/approvals/{$approval->id}/decide", ['keputusan' => 'setuju', 'catatan' => 'Bayar'])->assertOk();

    payAs($this->pengadaan)->getJson('/api/pembayaran-pemasok')->assertOk()
        ->assertJsonPath('data.0.status', 'dialokasikan')->assertJsonPath('data.0.bisaTarik', false)
        ->assertJsonPath('data.0.riwayat.0.tipe', 'disetujui');
    expect(SupplierInvoice::find($this->f1))->status->value->toBe('dibayar_sebagian')->dibayar->toBe('150000.00')
        ->and(SupplierInvoice::find($this->f2))->status->value->toBe('lunas')
        ->and(SupplierInvoicePayment::where('supplier_payment_id', $id)->count())->toBe(2)
        ->and(AuditLog::where('action', 'supplier_payment.approved')->exists())->toBeTrue();

    $f1 = collect(payAs($this->pengadaan)->getJson('/api/faktur-pemasok')->json('data'))->firstWhere('id', $this->f1);
    expect($f1['sisa'])->toEqual(250000)->and($f1['diproses'])->toEqual(0)
        ->and($f1['pembayaran'][0]['pembayaran']['id'])->toBe($id)->and($f1['bisaBayar'])->toBeTrue();
});

it('kembali ke draft bila ditarik, ditolak tidak mengubah faktur, dan membatalkan draft', function () {
    payFlow($this->admin);
    $api = payAs($this->pengadaan);
    $id = $api->postJson('/api/pembayaran-pemasok', ($this->body)(['ajukan' => true]))->assertCreated()->json('id');

    $api->postJson("/api/pembayaran-pemasok/{$id}/tarik", ['catatan' => 'Salah nominal'])->assertOk()
        ->assertJsonPath('status', 'draft')->assertJsonPath('riwayat.0.tipe', 'ditarik');
    // Draft diubah lalu diajukan ulang (pengajuan baru di Pusat Persetujuan).
    $api->putJson("/api/pembayaran-pemasok/{$id}", ($this->body)(['alokasi' => [['fakturId' => $this->f1, 'jumlah' => 400000]]]))->assertOk()
        ->assertJsonPath('total', 400000);
    $api->postJson("/api/pembayaran-pemasok/{$id}/ajukan")->assertOk()->assertJsonPath('status', 'menunggu_persetujuan');

    $baru = ApprovalRequest::query()->latest('id')->first();
    payAs($this->admin)->postJson("/api/approvals/{$baru->id}/decide", ['keputusan' => 'tolak', 'catatan' => 'Belum ada dana'])->assertOk();
    payAs($this->pengadaan)->getJson('/api/pembayaran-pemasok')->assertOk()->assertJsonPath('data.0.status', 'ditolak');
    expect(SupplierInvoice::find($this->f1)->dibayar)->toBe('0.00')->and(SupplierInvoicePayment::count())->toBe(0);

    // Draft lain dibatalkan.
    $api = payAs($this->pengadaan);
    $draft = $api->postJson('/api/pembayaran-pemasok', ($this->body)())->assertCreated()->json('id');
    $api->postJson("/api/pembayaran-pemasok/{$draft}/batalkan", ['alasan' => 'Tidak jadi'])->assertOk()
        ->assertJsonPath('status', 'dibatalkan')->assertJsonPath('bisaAjukan', false);
    $api->postJson("/api/pembayaran-pemasok/{$draft}/ajukan")->assertUnprocessable()->assertJsonValidationErrors(['status']);
});
