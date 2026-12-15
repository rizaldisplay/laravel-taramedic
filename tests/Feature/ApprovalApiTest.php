<?php

use App\Actions\Approval\SaveApprovalFlow;
use App\Actions\Approval\SubmitApprovalRequest;
use App\Enums\Approval\JenisDokumen;
use App\Enums\UserRole;
use App\Events\ApprovalRequestDecided;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Event;

/**
 * Pusat Persetujuan: alur bertahap berversi (admin) dan Kotak Persetujuan
 * (setuju / kembalikan / tolak, tarik, ajukan ulang).
 */
function apvUser(UserRole $role, string $username): User
{
    return User::factory()->role($role)->create(['username' => $username, 'name' => ucfirst($username), 'password' => 'rahasia123']);
}

/** Request sebagai pengguna ini (guard JWT di-reset agar bisa berganti pengguna dalam satu test). */
function apvAs(User $user)
{
    // Kunci memakai hash password (salt acak per akun): id berulang antar-test karena RefreshDatabase,
    // dan token test lain tidak punya sesi (refresh token) di database test ini.
    static $tokens = [];
    $kunci = $user->id.'|'.$user->password;
    apvResetAuth();
    $tokens[$kunci] ??= test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
    apvResetAuth();

    return test()->withToken($tokens[$kunci]);
}

/** Guard JWT dan token yang sudah di-parse disimpan sebagai singleton; buang supaya request berikutnya membaca token baru. */
function apvResetAuth(): void
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
}

/** Alur aktif terbit: tahap 1 peran perawat, tahap 2 pengguna tertentu. */
function apvFlow(User $admin, array $jenis, array $tahapan): void
{
    app(SaveApprovalFlow::class)->handle(null, ['nama' => 'Alur Uji', 'jenisDokumen' => $jenis, 'tahapan' => $tahapan], $admin, true, true);
}

function apvSubmit(User $pengaju, JenisDokumen $jenis = JenisDokumen::PurchaseOrder): ApprovalRequest
{
    return app(SubmitApprovalRequest::class)->handle($jenis, $pengaju, [
        'nomorDokumen' => 'PO-001', 'judul' => 'Pembelian Paracetamol', 'ringkasan' => 'Stok menipis', 'unitPengaju' => 'Farmasi',
    ]);
}

beforeEach(function () {
    $this->admin = apvUser(UserRole::Admin, 'admin1');
    $this->perawat = apvUser(UserRole::Perawat, 'perawat1');
    $this->dokter = apvUser(UserRole::Dokter, 'dokter1');
    $this->farmasi = apvUser(UserRole::Farmasi, 'farmasi1');
});

it('menolak tanpa token dan membatasi pengaturan alur untuk admin', function () {
    $this->getJson('/api/approvals')->assertUnauthorized();
    $this->getJson('/api/approval-flows')->assertUnauthorized();

    apvAs($this->perawat)->getJson('/api/approval-flows')->assertForbidden();
    apvAs($this->perawat)->postJson('/api/approval-flows', [])->assertForbidden();
    apvAs($this->perawat)->getJson('/api/approvals')->assertOk();
});

it('memvalidasi alur dan menerbitkan versi baru setiap terbit', function () {
    $api = apvAs($this->admin);

    $api->postJson('/api/approval-flows', [
        'nama' => 'PO', 'jenisDokumen' => ['bukan_jenis'],
        'tahapan' => [['nama' => '', 'targets' => [['type' => 'peran', 'value' => 'superuser']]]],
    ])->assertUnprocessable()->assertJsonValidationErrors(['jenisDokumen.0', 'tahapan.0.nama', 'tahapan.0.targets.0.value']);

    $payload = [
        'nama' => 'Alur PO', 'jenisDokumen' => ['purchase_order'],
        'tahapan' => [['nama' => 'Telaah Admin', 'targets' => [['type' => 'peran', 'value' => 'admin'], ['type' => 'peran', 'value' => 'admin']]]],
    ];

    // Draf: belum terbit, tidak bisa diaktifkan.
    $id = $api->postJson('/api/approval-flows', $payload)->assertCreated()
        ->assertJsonPath('data.versiTerbit', null)->assertJsonPath('data.statusLabel', 'Draf')
        ->assertJsonCount(1, 'data.tahapan.0.targets')
        ->json('data.id');
    $api->patchJson("/api/approval-flows/{$id}/active", ['aktif' => true])->assertUnprocessable()->assertJsonValidationErrors('aktif');

    $api->putJson("/api/approval-flows/{$id}", [...$payload, 'terbitkan' => true, 'aktif' => true])->assertOk()
        ->assertJsonPath('data.versiTerbit', 1)->assertJsonPath('data.aktif', true);
    $api->putJson("/api/approval-flows/{$id}", [...$payload, 'nama' => 'Alur PO v2', 'terbitkan' => true, 'aktif' => true])->assertOk()
        ->assertJsonPath('data.versiTerbit', 2)->assertJsonCount(2, 'data.riwayatVersi')
        ->assertJsonPath('data.tahapan.0.targets.0.label', 'Peran: Superadmin');

    // Alur lain tidak boleh aktif untuk jenis dokumen yang sama.
    $api->postJson('/api/approval-flows', [...$payload, 'nama' => 'Alur Ganda', 'terbitkan' => true, 'aktif' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('jenisDokumen');

    $api->getJson('/api/approval-flows/options')->assertOk()
        ->assertJsonCount(8, 'data.jenisDokumen')->assertJsonPath('data.peran.0.value', 'admin');
    expect(AuditLog::query()->where('action', 'approval_flow.published')->count())->toBe(2);
});

it('menolak pengajuan bila belum ada alur aktif untuk jenis dokumennya', function () {
    apvSubmit($this->farmasi);
})->throws(ApprovalException::class);

it('menjalankan rantai dua tahap sampai disetujui dan memberi tahu modul sumber', function () {
    Event::fake([ApprovalRequestDecided::class]);
    apvFlow($this->admin, ['purchase_order'], [
        ['nama' => 'Koordinator', 'targets' => [['type' => 'peran', 'value' => 'perawat']]],
        ['nama' => 'Penanggung Jawab', 'targets' => [['type' => 'pengguna', 'value' => (string) $this->dokter->id]]],
    ]);
    $req = apvSubmit($this->farmasi);
    expect($req->nomor)->toStartWith('PST-');

    // Tahap 1 hanya di kotak masuk perawat; dokter belum.
    apvAs($this->perawat)->getJson('/api/approvals')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('jumlah.kotak_masuk', 1)->assertJsonPath('data.0.namaTahapAktif', 'Koordinator');
    apvAs($this->dokter)->getJson('/api/approvals')->assertOk()->assertJsonCount(0, 'data');
    apvAs($this->dokter)->postJson("/api/approvals/{$req->id}/decide", ['keputusan' => 'setuju'])->assertForbidden();
    apvAs($this->farmasi)->getJson('/api/approvals?tab=pengajuan_saya')->assertOk()
        ->assertJsonPath('jumlah.pengajuan_saya', 1)->assertJsonPath('data.0.status', 'menunggu');

    apvAs($this->perawat)->getJson("/api/approvals/{$req->id}")->assertOk()
        ->assertJsonPath('data.izin.keputusan.1.value', 'kembalikan')
        ->assertJsonPath('data.rantai.1.penyetuju.0.label', 'Dokter1');
    apvAs($this->perawat)->postJson("/api/approvals/{$req->id}/decide", ['keputusan' => 'setuju', 'catatan' => 'Sesuai'])
        ->assertOk()->assertJsonPath('data.tahapAktif', 2)->assertJsonPath('data.rantai.0.status', 'disetujui');
    Event::assertNotDispatched(ApprovalRequestDecided::class);

    apvAs($this->dokter)->getJson('/api/approvals')->assertJsonCount(1, 'data');
    apvAs($this->dokter)->postJson("/api/approvals/{$req->id}/decide", ['keputusan' => 'setuju'])
        ->assertOk()->assertJsonPath('data.status', 'disetujui')->assertJsonPath('data.izin.keputusan', []);

    Event::assertDispatched(ApprovalRequestDecided::class, fn ($e) => $e->request->is($req) && $e->keputusan->value === 'setuju');
    apvAs($this->perawat)->getJson('/api/approvals?tab=riwayat')->assertJsonCount(1, 'data')->assertJsonPath('data.0.statusLabel', 'Disetujui');
    apvAs($this->perawat)->getJson("/api/approvals/{$req->id}")->assertOk()->assertJsonCount(3, 'data.riwayat');
});

it('melarang pengaju memutuskan pengajuannya sendiri dan menyembunyikan dari yang tidak terlibat', function () {
    apvFlow($this->admin, ['purchase_order'], [['nama' => 'Telaah', 'targets' => [['type' => 'peran', 'value' => 'perawat']]]]);
    $pengaju = apvUser(UserRole::Perawat, 'perawat2');
    $req = apvSubmit($pengaju);

    apvAs($pengaju)->getJson('/api/approvals')->assertJsonCount(0, 'data');
    apvAs($pengaju)->postJson("/api/approvals/{$req->id}/decide", ['keputusan' => 'setuju'])
        ->assertForbidden()->assertJsonPath('error_code', 'APPROVAL_FORBIDDEN');

    // Farmasi tidak terlibat: tidak boleh melihat detail (IDOR).
    apvAs($this->farmasi)->getJson("/api/approvals/{$req->id}")->assertForbidden();
    apvAs($this->farmasi)->postJson("/api/approvals/{$req->id}/decide", ['keputusan' => 'setuju'])->assertForbidden();
    // Admin boleh melihat (pengawasan) tapi bukan penyetuju.
    apvAs($this->admin)->getJson("/api/approvals/{$req->id}")->assertOk()->assertJsonPath('data.izin.keputusan', []);
});

it('mewajibkan catatan, mengembalikan untuk revisi, lalu diajukan ulang dan ditarik', function () {
    apvFlow($this->admin, ['purchase_order', 'pembayaran_pemasok'], [['nama' => 'Telaah', 'targets' => [['type' => 'peran', 'value' => 'perawat']]]]);
    $req = apvSubmit($this->farmasi);
    $api = apvAs($this->perawat);

    $api->postJson("/api/approvals/{$req->id}/decide", ['keputusan' => 'tolak'])->assertUnprocessable()->assertJsonValidationErrors('catatan');
    $api->postJson("/api/approvals/{$req->id}/decide", ['keputusan' => 'batal'])->assertUnprocessable()->assertJsonValidationErrors('keputusan');
    $api->postJson("/api/approvals/{$req->id}/decide", ['keputusan' => 'kembalikan', 'catatan' => 'Lampirkan penawaran harga'])
        ->assertOk()->assertJsonPath('data.status', 'dikembalikan')->assertJsonPath('data.tahapAktif', null);

    // Pembayaran pemasok hanya Setuju / Tolak.
    $bayar = apvSubmit($this->farmasi, JenisDokumen::PembayaranPemasok);
    $api->postJson("/api/approvals/{$bayar->id}/decide", ['keputusan' => 'kembalikan', 'catatan' => 'Cek ulang'])
        ->assertUnprocessable()->assertJsonValidationErrors('keputusan');

    $owner = apvAs($this->farmasi);
    $owner->getJson("/api/approvals/{$req->id}")->assertJsonPath('data.izin.bisaAjukanUlang', true);
    $owner->postJson("/api/approvals/{$req->id}/resubmit", ['catatan' => 'Penawaran dilampirkan'])
        ->assertOk()->assertJsonPath('data.status', 'menunggu')->assertJsonPath('data.tahapAktif', 1)
        ->assertJsonPath('data.rantai.0.status', 'aktif');
    $owner->postJson("/api/approvals/{$req->id}/resubmit")->assertUnprocessable();
    $owner->postJson("/api/approvals/{$req->id}/cancel")->assertOk()->assertJsonPath('data.status', 'dibatalkan');
    $owner->postJson("/api/approvals/{$req->id}/cancel")->assertUnprocessable();

    // Bukan pengaju tidak boleh menarik.
    apvAs($this->perawat)->postJson("/api/approvals/{$bayar->id}/cancel")->assertForbidden();
    expect(AuditLog::query()->where('action', 'approval.decided')->count())->toBe(1);
});

it('tidak mengubah rantai pengajuan yang berjalan saat alur diterbitkan ulang', function () {
    apvFlow($this->admin, ['purchase_order'], [['nama' => 'Telaah Lama', 'targets' => [['type' => 'peran', 'value' => 'perawat']]]]);
    $req = apvSubmit($this->farmasi);

    $flow = $req->flow;
    app(SaveApprovalFlow::class)->handle($flow, ['nama' => 'Alur Baru', 'jenisDokumen' => ['purchase_order'],
        'tahapan' => [['nama' => 'Telaah Baru', 'targets' => [['type' => 'peran', 'value' => 'dokter']]]]], $this->admin, true, true);

    expect($req->fresh()->steps->first()->nama_tahap)->toBe('Telaah Lama')
        ->and($req->fresh()->flow_versi)->toBe(1)
        ->and(apvSubmit($this->farmasi)->steps->first()->nama_tahap)->toBe('Telaah Baru');
});

it('membuat pengajuan contoh lewat perintah artisan', function () {
    apvFlow($this->admin, ['retur_pemasok'], [['nama' => 'Telaah', 'targets' => [['type' => 'peran', 'value' => 'admin']]]]);

    $this->artisan('approvals:contoh', ['jenis' => 'retur_pemasok', 'pengaju' => 'farmasi1'])->assertSuccessful();
    $this->artisan('approvals:contoh', ['jenis' => 'purchase_order', 'pengaju' => 'farmasi1'])->assertFailed();
    expect(ApprovalRequest::query()->sole()->judul)->toBe('[CONTOH] Retur Pemasok');
});
