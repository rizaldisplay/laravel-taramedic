<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DrugPrice;
use App\Models\DrugProduct;
use App\Models\PharmacyReference;
use App\Models\User;
use App\Services\Farmasi\ImporEksporFarmasiService;
use Database\Seeders\FarmasiMasterSeeder;

/**
 * Master Data Farmasi (/api/master-farmasi/*): referensi, produsen, produk (+ kemasan, kesiapan SATUSEHAT),
 * tarif (+ riwayat). Produk & tarif memakai tabel drug_products / drug_prices yang sama dengan endpoint lama.
 */
function mfToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    $user = User::factory()->role($role)->create(['username' => 'mf_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');

    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function mfProduk(array $o = []): array
{
    return [
        'kelas' => 'Obat', 'kfaCode' => '93000123', 'nama' => 'Paracetamol 500 mg Tablet', 'namaGenerik' => 'Paracetamol',
        'bahanAktif' => 'Paracetamol', 'kekuatan' => '500', 'satuanKekuatan' => 'mg', 'bentukSediaan' => 'Tablet',
        'golongan' => 'Obat Bebas', 'statusFormularium' => 'Formularium', 'jenisProduk' => 'Generik',
        'satuanDasar' => 'Tablet', 'rute' => ['Oral'], ...$o,
    ];
}

function mfTarif(int $produkId, array $o = []): array
{
    return [
        'produkId' => $produkId, 'penjamin' => 'Umum', 'satuan' => 'Tablet', 'tarif' => 1500, 'diskonPersen' => 0,
        'pajakPersen' => 11, 'jenisPajak' => 'ppn', 'berlakuMulai' => '2026-01-01', ...$o,
    ];
}

it('wajib login; dokter & perawat hanya membaca; admin & farmasi mengubah', function () {
    $this->getJson('/api/master-farmasi/produk')->assertUnauthorized();
    $this->getJson('/api/master-farmasi/opsi')->assertUnauthorized();
    $this->getJson('/api/master-farmasi/opsi/produk')->assertUnauthorized();

    $dokter = mfToken(UserRole::Dokter);
    $this->withToken($dokter)->getJson('/api/master-farmasi/produk')->assertOk();
    $this->withToken($dokter)->getJson('/api/master-farmasi/referensi?jenis=signa')->assertOk();
    $this->withToken($dokter)->postJson('/api/master-farmasi/produk', mfProduk())->assertForbidden();
    $this->withToken($dokter)->postJson('/api/master-farmasi/referensi', ['jenis' => 'signa', 'kode' => '1X1', 'nama' => 'x'])->assertForbidden();
    $this->withToken($dokter)->postJson('/api/master-farmasi/produsen', ['nama' => 'Kimia Farma'])->assertForbidden();
    $this->withToken($dokter)->postJson('/api/master-farmasi/tarif', mfTarif(1))->assertForbidden();
});

it('farmasi boleh mengelola master', function () {
    $token = mfToken(UserRole::Farmasi);
    $this->withToken($token)->postJson('/api/master-farmasi/referensi', ['jenis' => 'signa', 'kode' => '1x1', 'nama' => 'Sehari 1 kali 1'])
        ->assertCreated()->assertJsonPath('data.kode', '1X1');
});

it('referensi: validasi kode per jenis, unik per jenis, status, dan hapus yang belum dipakai', function () {
    $token = mfToken();

    $this->withToken($token)->getJson('/api/master-farmasi/referensi')->assertUnprocessable()->assertJsonValidationErrors('jenis');
    // Bahan aktif = KFA zat aktif 91 + 6 digit; bentuk sediaan = medication-form BSxxx.
    $this->withToken($token)->postJson('/api/master-farmasi/referensi', ['jenis' => 'bahan_aktif', 'kode' => '93000001', 'nama' => 'Paracetamol'])
        ->assertUnprocessable()->assertJsonValidationErrors('kode');
    $this->withToken($token)->postJson('/api/master-farmasi/referensi', ['jenis' => 'bentuk_sediaan', 'kode' => 'TAB', 'nama' => 'Tablet'])
        ->assertUnprocessable()->assertJsonValidationErrors('kode');

    $id = $this->withToken($token)->postJson('/api/master-farmasi/referensi', ['jenis' => 'bentuk_sediaan', 'kode' => 'bs023', 'nama' => 'Tablet'])
        ->assertCreated()->assertJsonPath('data.kode', 'BS023')->json('data.id');
    $this->withToken($token)->postJson('/api/master-farmasi/referensi', ['jenis' => 'bentuk_sediaan', 'kode' => 'BS023', 'nama' => 'Lain'])
        ->assertUnprocessable()->assertJsonValidationErrors('kode');

    $this->withToken($token)->postJson('/api/master-farmasi/referensi', [
        'jenis' => 'formularium', 'kode' => 'FORM-STD', 'nama' => 'Formularium klinik', 'approvalRequired' => true, 'cakupan' => 'Semua poli',
    ])->assertCreated()->assertJsonPath('data.approvalRequired', true)->assertJsonPath('data.cakupan', 'Semua poli');

    $this->withToken($token)->getJson('/api/master-farmasi/referensi?jenis=bentuk_sediaan&q=tab')
        ->assertOk()->assertJsonPath('meta.totalData', 1)->assertJsonPath('data.0.sistemKode', 'http://terminology.kemkes.go.id/CodeSystem/medication-form');

    // Dipakai produk -> tidak bisa dihapus, hanya dinonaktifkan.
    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk())->assertCreated();
    $this->withToken($token)->deleteJson("/api/master-farmasi/referensi/{$id}")->assertUnprocessable()->assertJsonValidationErrors('referensi');
    $this->withToken($token)->patchJson("/api/master-farmasi/referensi/{$id}/status", ['aktif' => false])
        ->assertOk()->assertJsonPath('data.status', 'nonaktif');

    $signa = $this->withToken($token)->postJson('/api/master-farmasi/referensi', ['jenis' => 'signa', 'kode' => 'PRN', 'nama' => 'Bila perlu'])->json('data.id');
    $this->withToken($token)->deleteJson("/api/master-farmasi/referensi/{$signa}")->assertOk();
    expect(PharmacyReference::find($signa))->toBeNull()
        ->and(AuditLog::query()->where('action', 'farmasi.referensi.delete')->count())->toBe(1);

    $this->withToken($token)->getJson('/api/master-farmasi/ringkasan')
        ->assertOk()->assertJsonPath('referensi.bentuk_sediaan.total', 1)->assertJsonPath('referensi.bentuk_sediaan.aktif', 0);
});

it('produsen: kode otomatis MFR-xxxxxx dan nama tersalin ke produk', function () {
    $token = mfToken();

    $this->withToken($token)->postJson('/api/master-farmasi/produsen', ['nama' => ''])->assertUnprocessable()->assertJsonValidationErrors('nama');
    $a = $this->withToken($token)->postJson('/api/master-farmasi/produsen', ['nama' => 'Kimia Farma', 'negaraAsal' => 'Indonesia'])
        ->assertCreated()->assertJsonPath('data.kode', 'MFR-000001')->json('data.id');
    $this->withToken($token)->postJson('/api/master-farmasi/produsen', ['nama' => 'Kalbe'])->assertJsonPath('data.kode', 'MFR-000002');

    $produk = $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['produsenId' => $a]))
        ->assertCreated()->assertJsonPath('data.produsen', 'Kimia Farma')->json('data.id');

    $this->withToken($token)->putJson("/api/master-farmasi/produsen/{$a}", ['nama' => 'PT Kimia Farma'])->assertOk();
    expect(DrugProduct::find($produk)->manufacturer)->toBe('PT Kimia Farma');

    $this->withToken($token)->patchJson("/api/master-farmasi/produsen/{$a}/status", ['aktif' => false])->assertJsonPath('data.status', 'Nonaktif');
    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['kfaCode' => null, 'produsenId' => $a]))
        ->assertUnprocessable()->assertJsonValidationErrors('produsenId');
    $this->withToken($token)->getJson('/api/master-farmasi/produsen?status=aktif')->assertJsonPath('meta.totalData', 1);
});

it('produk: KFA opsional tapi harus valid, kode lokal otomatis, kemasan, arsip', function () {
    $token = mfToken();

    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['kfaCode' => '12345']))
        ->assertUnprocessable()->assertJsonValidationErrors('kfaCode');
    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['rute' => ['Rektal']]))
        ->assertUnprocessable()->assertJsonValidationErrors('rute.0');
    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['nama' => '']))
        ->assertUnprocessable()->assertJsonValidationErrors('nama');

    $r = $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk())->assertCreated()
        ->assertJsonPath('data.kodeLokal', 'OBT-0001')
        ->assertJsonPath('data.rute', ['Oral'])
        ->assertJsonPath('data.status', 'Aktif');
    $id = $r->json('data.id');
    expect(DrugProduct::find($id)->routes)->toBe([['kode' => 'PO', 'label' => 'Oral']]);

    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk())->assertUnprocessable()->assertJsonValidationErrors('kfaCode');
    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['kfaCode' => null, 'kelas' => 'BMHP', 'nama' => 'Kasa Steril']))
        ->assertCreated()->assertJsonPath('data.kodeLokal', 'OBT-0002')->assertJsonPath('data.satusehat.status', 'tidak_berlaku');

    $this->withToken($token)->postJson("/api/master-farmasi/produk/{$id}/kemasan", ['satuan' => 'Strip', 'isi' => 10])
        ->assertCreated()->assertJsonPath('data.kemasan.0.kode', 'STRIP')->assertJsonPath('data.kemasan.0.isi', 10);
    $this->withToken($token)->postJson("/api/master-farmasi/produk/{$id}/kemasan", ['satuan' => 'strip', 'isi' => 5])
        ->assertUnprocessable()->assertJsonValidationErrors('satuan');
    $this->withToken($token)->postJson("/api/master-farmasi/produk/{$id}/kemasan", ['satuan' => 'Box', 'isi' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('isi');

    $this->withToken($token)->getJson('/api/master-farmasi/produk?q=parac&kelas=Obat')->assertJsonPath('meta.totalData', 1);

    $this->withToken($token)->patchJson("/api/master-farmasi/produk/{$id}/status", ['aktif' => false])->assertJsonPath('data.status', 'Diarsipkan');
    $this->withToken($token)->getJson('/api/master-farmasi/produk?status=diarsipkan')->assertJsonPath('meta.totalData', 1);

    // Endpoint lama tetap membaca tabel yang sama.
    $this->withToken($token)->getJson('/api/farmasi/produk-obat')->assertOk();
    expect(AuditLog::query()->where('action', 'farmasi.produk.create')->count())->toBe(2);
});

it('produk: kesiapan dan pratinjau FHIR Medication SATUSEHAT', function () {
    $token = mfToken();
    $this->seed(FarmasiMasterSeeder::class);
    $this->withToken($token)->postJson('/api/master-farmasi/referensi', ['jenis' => 'bentuk_sediaan', 'kode' => 'BS066', 'nama' => 'Tablet']);
    $this->withToken($token)->postJson('/api/master-farmasi/referensi', ['jenis' => 'bahan_aktif', 'kode' => '91000330', 'nama' => 'Paracetamol']);

    $tanpaKfa = $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['kfaCode' => null]))
        ->assertJsonPath('data.satusehat.status', 'perlu_dilengkapi')->json('data.id');
    $this->withToken($token)->getJson("/api/master-farmasi/produk/{$tanpaKfa}/satusehat")
        ->assertOk()->assertJsonPath('kendala.0', 'Kode KFA produk belum diisi.');

    $id = $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['nama' => 'Paracetamol Tablet']))
        ->assertJsonPath('data.satusehat.status', 'siap')->json('data.id');

    $res = $this->withToken($token)->getJson("/api/master-farmasi/produk/{$id}/satusehat")->assertOk()
        ->assertJsonPath('status', 'siap')
        ->assertJsonPath('resource.resourceType', 'Medication')
        ->assertJsonPath('resource.code.coding.0.system', 'http://sys-ids.kemkes.go.id/kfa')
        ->assertJsonPath('resource.code.coding.0.code', '93000123')
        ->assertJsonPath('resource.form.coding.0.code', 'BS066')
        ->assertJsonPath('resource.ingredient.0.itemCodeableConcept.coding.0.code', '91000330')
        ->assertJsonPath('resource.extension.0.valueCodeableConcept.coding.0.code', 'NC');
    expect($res->json('resource.ingredient.0.strength.numerator.code'))->toBe('mg')
        ->and($res->json('resource.ingredient.0.strength.denominator.code'))->toBe('TAB');
});

it('tarif: tumpang tindih ditolak, diskon/pajak tersimpan, status & riwayat', function () {
    $token = mfToken();
    $produk = $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk())->json('data.id');

    $this->withToken($token)->postJson('/api/master-farmasi/tarif', mfTarif($produk, ['tarif' => 0]))
        ->assertUnprocessable()->assertJsonValidationErrors('tarif');
    $this->withToken($token)->postJson('/api/master-farmasi/tarif', mfTarif($produk, ['penjamin' => 'Perusahaan']))
        ->assertUnprocessable()->assertJsonValidationErrors('penjamin');

    $id = $this->withToken($token)->postJson('/api/master-farmasi/tarif', mfTarif($produk))->assertCreated()
        ->assertJsonPath('data.pajakPersen', 11)->assertJsonPath('data.jenisPajak', 'ppn')
        ->assertJsonPath('data.status', 'Aktif')->assertJsonPath('data.kodeObat', 'OBT-0001')->json('data.id');

    // Irisan masa berlaku untuk produk + penjamin + satuan yang sama.
    $this->withToken($token)->postJson('/api/master-farmasi/tarif', mfTarif($produk, ['berlakuMulai' => '2026-06-01']))
        ->assertUnprocessable()->assertJsonValidationErrors('berlakuMulai');
    // Tarif nonaktif boleh dibuat (tidak diperiksa).
    $nonaktif = $this->withToken($token)->postJson('/api/master-farmasi/tarif', mfTarif($produk, ['berlakuMulai' => '2026-06-01', 'status' => 'Nonaktif']))
        ->assertCreated()->assertJsonPath('data.status', 'Nonaktif')->json('data.id');
    $this->withToken($token)->patchJson("/api/master-farmasi/tarif/{$nonaktif}/status", ['status' => 'Aktif'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');

    $this->withToken($token)->putJson("/api/master-farmasi/tarif/{$id}", mfTarif($produk, ['tarif' => 2000, 'diskonPersen' => 5]))
        ->assertOk()->assertJsonPath('data.tarif', 2000)->assertJsonPath('data.diskonPersen', 5);

    $this->withToken($token)->patchJson("/api/master-farmasi/tarif/{$nonaktif}/status", ['status' => 'Diarsipkan'])
        ->assertOk()->assertJsonPath('data.status', 'Diarsipkan');
    expect(DrugPrice::find($nonaktif)->diarsipkan_at)->not->toBeNull();

    $this->withToken($token)->getJson('/api/master-farmasi/tarif?status=diarsipkan')->assertJsonPath('meta.totalData', 1);
    $this->withToken($token)->getJson('/api/master-farmasi/tarif?penjamin=Umum&status=aktif')->assertJsonPath('meta.totalData', 1);

    $this->withToken($token)->getJson('/api/master-farmasi/tarif/riwayat?jenisPerubahan=Perubahan%20Tarif')->assertOk()
        ->assertJsonPath('meta.totalData', 1)
        ->assertJsonPath('data.0.tarifLama', 1500)
        ->assertJsonPath('data.0.tarifBaru', 2000);
    $this->withToken($token)->getJson('/api/master-farmasi/tarif/riwayat')->assertJsonPath('meta.totalData', 4);

    // Produk diarsipkan tidak bisa diberi tarif baru.
    $this->withToken($token)->patchJson("/api/master-farmasi/produk/{$produk}/status", ['aktif' => false]);
    $this->withToken($token)->postJson('/api/master-farmasi/tarif', mfTarif($produk, ['penjamin' => 'BPJS Kesehatan']))
        ->assertUnprocessable()->assertJsonValidationErrors('produkId');
});

it('opsi berisi data aktif dan enum untuk form', function () {
    $token = mfToken(UserRole::Perawat);
    $this->seed(FarmasiMasterSeeder::class);

    $this->withToken($token)->getJson('/api/master-farmasi/opsi')->assertOk()
        ->assertJsonCount(5, 'rutePemberian')
        ->assertJsonCount(5, 'golonganObat')
        ->assertJsonCount(3, 'kelas')
        ->assertJsonCount(3, 'penjamin')
        ->assertJsonPath('rute.0.value', 'Inhalasi')
        ->assertJsonMissingPath('produk');
});

it('opsi produk untuk form tarif berisi produk aktif dan kemasan aktif saja', function () {
    $token = mfToken(UserRole::Farmasi);
    $a = $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk())->json('data.id');
    $b = $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['kfaCode' => null, 'nama' => 'Zinc Tablet']))->json('data.id');
    $this->withToken($token)->postJson("/api/master-farmasi/produk/{$a}/kemasan", ['satuan' => 'Strip', 'isi' => 10]);
    $this->withToken($token)->patchJson("/api/master-farmasi/produk/{$b}/status", ['aktif' => false]);

    $this->withToken($token)->getJson('/api/master-farmasi/opsi/produk')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.kode', 'OBT-0001')
        ->assertJsonPath('data.0.satuanDasar', 'Tablet')
        ->assertJsonPath('data.0.kemasan', ['Strip']);

    $this->withToken($token)->getJson('/api/master-farmasi/ringkasan')->assertOk()
        ->assertJsonPath('produk.total', 2)->assertJsonPath('produk.aktif', 1)
        ->assertJsonPath('produk.diarsipkan', 1)->assertJsonPath('produk.siapSatuSehat', 1)
        ->assertJsonPath('produsen.total', 0);
});

it('seeder aman dijalankan ulang', function () {
    $this->seed(FarmasiMasterSeeder::class);
    $n = PharmacyReference::count();
    PharmacyReference::where('kode', 'PO')->update(['nama' => 'Per Oral (diubah)']);
    $this->seed(FarmasiMasterSeeder::class);

    expect(PharmacyReference::count())->toBe($n)
        ->and(PharmacyReference::where('kode', 'PO')->value('nama'))->toBe('Per Oral (diubah)');
});

it('impor & ekspor produk: wajib login dan hak kelola', function () {
    $this->postJson('/api/master-farmasi/produk/import', ['rows' => [['nama_produk' => 'X']]])->assertUnauthorized();
    $this->getJson('/api/master-farmasi/produk/ekspor')->assertUnauthorized();
    $this->postJson('/api/master-farmasi/tarif/import', ['rows' => [['kode_obat' => 'X']]])->assertUnauthorized();

    $dokter = mfToken(UserRole::Dokter);
    $this->withToken($dokter)->postJson('/api/master-farmasi/produk/import', ['rows' => [['nama_produk' => 'X']]])->assertForbidden();
    $this->withToken($dokter)->postJson('/api/master-farmasi/tarif/import', ['rows' => [['kode_obat' => 'X']]])->assertForbidden();
    $this->withToken($dokter)->get('/api/master-farmasi/produk/ekspor')->assertOk(); // baca boleh
});

it('impor produk: upsert per kode lokal, sel kosong tidak menimpa, baris gagal dilaporkan', function () {
    $token = mfToken();
    $this->seed(FarmasiMasterSeeder::class);
    $mfr = $this->withToken($token)->postJson('/api/master-farmasi/produsen', ['nama' => 'Kimia Farma'])->json('data.kode');

    $this->withToken($token)->postJson('/api/master-farmasi/produk/import', ['rows' => []])->assertUnprocessable();
    $this->withToken($token)->postJson('/api/master-farmasi/produk/import', ['kelas' => 'Lain', 'rows' => [['nama_produk' => 'X']]])
        ->assertUnprocessable()->assertJsonValidationErrors('kelas');

    $baris = fn (array $o) => [
        'kode_lokal' => 'obt-0100', 'kode_kfa' => '93000123', 'nama_produk' => 'Paracetamol 500 mg Tablet',
        'nama_generik' => 'Paracetamol', 'kekuatan' => '500', 'satuan_kekuatan' => 'mg', 'bentuk_sediaan' => 'Tablet',
        'golongan' => 'Obat Bebas', 'produsen' => $mfr, 'status_formularium' => 'Non-Formularium',
        'satuan_dasar' => 'Tablet', 'rute' => 'PO|Intravena', ...$o,
    ];

    $h = $this->withToken($token)->postJson('/api/master-farmasi/produk/import', ['rows' => [
        ['baris' => 2, ...$baris([])],
        ['baris' => 3, ...$baris(['kode_lokal' => 'OBT-0101', 'kode_kfa' => '123'])],
        ['baris' => 4, ...$baris(['kode_lokal' => 'OBT-0102', 'kode_kfa' => '', 'produsen' => 'Tidak Ada'])],
        ['baris' => 5, ...$baris(['kode_lokal' => 'OBT-0103', 'kode_kfa' => '', 'rute' => 'Rektal'])],
        ['baris' => 6, 'kode_lokal' => '', 'nama_produk' => 'Kasa Steril', 'nama_generik' => 'Kasa', 'kekuatan' => '1',
            'satuan_kekuatan' => 'g', 'bentuk_sediaan' => 'Lembar', 'satuan_dasar' => 'Pcs'],
    ]])->assertOk()->json('data');

    expect($h['dibuat'])->toBe(2)
        ->and(collect($h['gagal'])->pluck('baris')->all())->toBe([3, 4, 5])
        ->and($h['gagal'][0]['pesan'])->toContain('KFA');

    $p = DrugProduct::where('kode_lokal', 'OBT-0100')->first();
    expect($p->formulary_status->value)->toBe('Non-formularium')
        ->and($p->manufacturer)->toBe('Kimia Farma')
        ->and($p->routes)->toBe([['kode' => 'PO', 'label' => 'Oral'], ['kode' => 'IV', 'label' => 'Intravena']]);
    // Kelas bawaan (tanpa kolom kelas) mengikuti grup tombol; kode lokal kosong = otomatis.
    expect(DrugProduct::where('name', 'Kasa Steril')->value('kelas'))->toBe('Obat');

    // Baris kedua: hanya merek & status diisi -> kolom lain tetap; impor ulang tanpa perubahan = tidakBerubah.
    $h2 = $this->withToken($token)->postJson('/api/master-farmasi/produk/import', ['kelas' => 'BMHP', 'rows' => [
        ['kode_lokal' => 'OBT-0100', 'merek' => 'Sanmol', 'status' => 'diarsipkan'],
        ['kode_lokal' => 'OBT-0100'],
    ]])->assertOk()->json('data');
    expect($h2)->toMatchArray(['dibuat' => 0, 'diperbarui' => 1, 'tidakBerubah' => 1]);
    $p->refresh();
    expect($p->brand_name)->toBe('Sanmol')->and($p->is_active)->toBeFalse()->and($p->kfa_code)->toBe('93000123');
});

it('ekspor produk: CSV per kelompok dengan kolom template dan pelindung formula', function () {
    $token = mfToken();
    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['nama' => '=HYPERLINK("x")']));
    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk(['kfaCode' => null, 'kelas' => 'BMHP', 'nama' => 'Kasa Steril']));

    $csv = $this->withToken($token)->get('/api/master-farmasi/produk/ekspor?kelompok=obat')->assertOk()->streamedContent();
    $baris = array_values(array_filter(explode("\n", trim(substr($csv, 3)))));
    expect($baris[0])->toBe(implode(',', ImporEksporFarmasiService::KOLOM_PRODUK))
        ->and(count($baris))->toBe(2)
        ->and($baris[1])->toContain("'=HYPERLINK")->toContain('Oral');

    $bmhp = $this->withToken($token)->get('/api/master-farmasi/produk/ekspor?kelompok=bmhp')->streamedContent();
    expect($bmhp)->toContain('Kasa Steril')->not->toContain('HYPERLINK');
});

it('impor & ekspor tarif: kunci produk+penjamin+satuan+mulai, tumpang tindih dilaporkan', function () {
    $token = mfToken(UserRole::Farmasi);
    $this->withToken($token)->postJson('/api/master-farmasi/produk', mfProduk());

    $h = $this->withToken($token)->postJson('/api/master-farmasi/tarif/import', ['rows' => [
        ['baris' => 2, 'kode_obat' => 'obt-0001', 'penjamin' => 'umum', 'satuan' => 'Tablet', 'tarif' => 'Rp 1.500', 'pajak_persen' => '11', 'jenis_pajak' => 'PPN 11%', 'berlaku_mulai' => '01/01/2026'],
        ['baris' => 3, 'kode_obat' => 'OBT-0001', 'penjamin' => 'BPJS', 'tarif' => '1200', 'berlaku_mulai' => '2026-01-01'],
        ['baris' => 4, 'kode_obat' => 'OBT-0001', 'penjamin' => 'Umum', 'satuan' => 'Tablet', 'tarif' => '1700', 'berlaku_mulai' => '2026-06-01'],
        ['baris' => 5, 'kode_obat' => 'OBT-9999', 'penjamin' => 'Umum', 'tarif' => '1'],
        ['baris' => 6, 'kode_obat' => 'OBT-0001', 'penjamin' => 'Perusahaan', 'tarif' => '1'],
    ]])->assertOk()->json('data');

    expect($h['dibuat'])->toBe(2)
        ->and(collect($h['gagal'])->pluck('baris')->all())->toBe([4, 5, 6])
        ->and($h['gagal'][0]['pesan'])->toContain('Bertabrakan');
    $umum = DrugPrice::where('penjamin', 'Umum')->first();
    expect((int) $umum->tarif)->toBe(1500)->and($umum->jenis_pajak)->toBe('ppn')
        ->and(DrugPrice::where('penjamin', 'BPJS Kesehatan')->value('satuan'))->toBe('Tablet'); // satuan dasar bawaan

    // Baris dengan kunci sama -> ubah tarif (tercatat di riwayat), bukan tarif baru.
    $h2 = $this->withToken($token)->postJson('/api/master-farmasi/tarif/import', ['rows' => [
        ['kode_obat' => 'OBT-0001', 'penjamin' => 'Umum', 'satuan' => 'tablet', 'tarif' => '1600', 'berlaku_mulai' => '2026-01-01'],
    ]])->json('data');
    expect($h2)->toMatchArray(['dibuat' => 0, 'diperbarui' => 1])
        ->and((int) $umum->fresh()->tarif)->toBe(1600)
        ->and(DrugPrice::count())->toBe(2);

    $csv = $this->withToken($token)->get('/api/master-farmasi/tarif/ekspor?penjamin=Umum')->assertOk()->streamedContent();
    expect($csv)->toContain(implode(',', ImporEksporFarmasiService::KOLOM_TARIF))
        ->toContain('OBT-0001')->toContain('1600')->not->toContain('BPJS');
});
