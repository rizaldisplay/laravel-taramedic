<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\LabCategory;
use App\Models\LabSpecimen;
use App\Models\LabTest;
use App\Models\User;
use App\Support\Terminology\Snomed;
use Database\Seeders\LaboratoriumMasterSeeder;

/**
 * Master Laboratorium: item pemeriksaan (LOINC, satuan UCUM, rentang rujukan), kategori, spesimen
 * (SNOMED CT), paket, pemetaan LOINC, impor/ekspor, dan kesiapan SATUSEHAT.
 */
function labToken(UserRole $role = UserRole::Admin): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    $user = User::factory()->role($role)->create(['username' => 'lab_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');

    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function labPayload(array $o = []): array
{
    return [
        'kode' => 'hem hb',
        'nama' => 'Hemoglobin',
        'kategoriId' => LabCategory::query()->where('kode', 'CAT-HEM')->value('id'),
        'spesimenId' => LabSpecimen::query()->where('kode', 'SPC-EDTA')->value('id'),
        'jenisHasil' => 'numerik',
        'metode' => 'SLS-Hemoglobin',
        'waktuMenit' => 45,
        'satuan' => 'g/dL',
        'loincCode' => '718-7',
        'loincDisplay' => 'Hemoglobin [Mass/volume] in Blood',
        ...$o,
    ];
}

beforeEach(fn () => $this->seed(LaboratoriumMasterSeeder::class));

it('memakai kode SNOMED spesimen yang valid', function () {
    expect(LabSpecimen::query()->count())->toBe(6);
    LabSpecimen::query()->each(fn (LabSpecimen $s) => expect(Snomed::isConceptId($s->snomed_code))->toBeTrue($s->kode));
    expect(Snomed::isConceptId('108252007'))->toBeTrue();
});

it('wajib login; dokter boleh membaca, hanya admin yang mengubah', function () {
    $this->getJson('/api/master-laboratorium/pemeriksaan')->assertUnauthorized();

    $dokter = labToken(UserRole::Dokter);
    $this->withToken($dokter)->getJson('/api/master-laboratorium/pemeriksaan')->assertOk();
    $this->withToken($dokter)->getJson('/api/master-laboratorium/kategori')->assertOk();
    $this->withToken($dokter)->postJson('/api/master-laboratorium/pemeriksaan', labPayload())->assertForbidden();
    $this->withToken($dokter)->postJson('/api/master-laboratorium/kategori', ['kode' => 'X', 'nama' => 'X'])->assertForbidden();
    $this->withToken(labToken(UserRole::Farmasi))->getJson('/api/master-laboratorium/pemeriksaan')->assertForbidden();
});

it('menambah item, menilai kesiapan SATUSEHAT, dan mengatur rentang rujukan', function () {
    $token = labToken();

    $res = $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload())->assertCreated();
    $res->assertJsonPath('data.kode', 'HEM-HB')
        ->assertJsonPath('data.loinc.status', 'perlu_ditinjau')
        ->assertJsonPath('data.satuSehat.status', 'siap')
        ->assertJsonPath('data.spesimen.snomedCode', '119297000');
    $id = $res->json('data.id');

    // LOINC salah check digit & numerik tanpa satuan ditolak/ditandai.
    $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload(['kode' => 'X1', 'loincCode' => '718-8']))
        ->assertUnprocessable()->assertJsonValidationErrors('loincCode');
    $tanpa = $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload(['kode' => 'X2', 'satuan' => null, 'loincCode' => null]))->assertCreated();
    expect($tanpa->json('data.satuSehat.status'))->toBe('perlu_dilengkapi')
        ->and(implode(' ', $tanpa->json('data.satuSehat.kendala')))->toContain('LOINC')->toContain('Satuan');
    $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload())->assertUnprocessable()->assertJsonValidationErrors('kode');

    $this->withToken($token)->putJson("/api/master-laboratorium/pemeriksaan/{$id}/rujukan", ['rujukan' => [
        ['kelompok' => 'Laki-laki Dewasa', 'nilaiNormal' => '13.2 – 17.3', 'batasBawah' => 13.2, 'batasAtas' => 17.3, 'nilaiKritis' => '< 7.0 atau > 20.0'],
        ['kelompok' => 'Perempuan Dewasa', 'nilaiNormal' => '11.7 – 15.5', 'batasBawah' => 15.5, 'batasAtas' => 11.7],
    ]])->assertUnprocessable()->assertJsonValidationErrors('rujukan.1.batasAtas');

    $this->withToken($token)->putJson("/api/master-laboratorium/pemeriksaan/{$id}/rujukan", ['rujukan' => [
        ['kelompok' => 'Laki-laki Dewasa', 'nilaiNormal' => '13.2 – 17.3', 'batasBawah' => 13.2, 'batasAtas' => 17.3, 'nilaiKritis' => '< 7.0 atau > 20.0'],
        ['kelompok' => 'Perempuan Dewasa', 'nilaiNormal' => '11.7 – 15.5', 'batasBawah' => 11.7, 'batasAtas' => 15.5],
    ]])->assertOk()->assertJsonCount(2, 'data.rujukan')->assertJsonPath('data.rujukan.0.batasBawah', 13.2);

    $fhir = $this->withToken($token)->getJson("/api/master-laboratorium/pemeriksaan/{$id}/satusehat")->assertOk();
    $fhir->assertJsonPath('fhir.serviceRequest.category.0.coding.0.code', '108252007')
        ->assertJsonPath('fhir.serviceRequest.code.coding.0.code', '718-7')
        ->assertJsonPath('fhir.specimen.type.coding.0.code', '119297000')
        ->assertJsonPath('fhir.observation.valueQuantity.code', 'g/dL')
        ->assertJsonPath('fhir.observation.referenceRange.0.low.value', 13.2)
        ->assertJsonPath('fhir.observation.referenceRange.1.text', 'Perempuan Dewasa: 11.7 – 15.5');

    expect(AuditLog::query()->where('action', 'lab.pemeriksaan.rujukan')->count())->toBe(1);
});

it('memvalidasi pemetaan LOINC dan meresetnya saat kode berubah', function () {
    $token = labToken();
    $id = $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload())->json('data.id');
    $kosong = $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload(['kode' => 'TANPA', 'loincCode' => null]))->json('data.id');

    $this->withToken($token)->patchJson("/api/master-laboratorium/pemeriksaan/{$kosong}/loinc", ['status' => 'terpetakan_lokal'])
        ->assertUnprocessable()->assertJsonValidationErrors('loincStatus');
    $this->withToken($token)->patchJson("/api/master-laboratorium/pemeriksaan/{$id}/loinc", ['status' => 'terpetakan_lokal'])
        ->assertOk()->assertJsonPath('data.loinc.status', 'terpetakan_lokal');
    $this->withToken($token)->getJson('/api/master-laboratorium/ringkasan')->assertJsonPath('pemetaanPerluDitinjau', 1);

    $ubah = labPayload(['loincCode' => '718-7', 'nama' => 'Hemoglobin (Hb)']);
    unset($ubah['kode']);
    $this->withToken($token)->putJson("/api/master-laboratorium/pemeriksaan/{$id}", $ubah)->assertOk()->assertJsonPath('data.loinc.status', 'terpetakan_lokal');
    $this->withToken($token)->putJson("/api/master-laboratorium/pemeriksaan/{$id}", [...$ubah, 'loincCode' => '4544-3'])->assertOk()->assertJsonPath('data.loinc.status', 'perlu_ditinjau');
    $this->withToken($token)->putJson("/api/master-laboratorium/pemeriksaan/{$id}", [...$ubah, 'kode' => 'GANTI'])->assertUnprocessable()->assertJsonValidationErrors('kode');

    $this->withToken($token)->getJson('/api/master-laboratorium/pemeriksaan?loinc=terpetakan_lokal')->assertJsonPath('meta.totalData', 0);
    $this->withToken($token)->getJson('/api/master-laboratorium/pemeriksaan?q=edta')->assertJsonPath('meta.totalData', 2);
    $this->withToken($token)->getJson('/api/master-laboratorium/pemeriksaan?q=4544')->assertJsonPath('meta.totalData', 1);
});

it('mengelola kategori, spesimen, dan paket tanpa hapus', function () {
    $token = labToken();
    $hb = $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload())->json('data.id');
    $gds = $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload([
        'kode' => 'KIM-GDS', 'nama' => 'Glukosa Sewaktu', 'loincCode' => '2345-7', 'satuan' => 'mg/dL',
        'kategoriId' => LabCategory::query()->where('kode', 'CAT-KIM')->value('id'),
        'spesimenId' => LabSpecimen::query()->where('kode', 'SPC-SERUM')->value('id'),
    ]))->json('data.id');

    $k = $this->withToken($token)->postJson('/api/master-laboratorium/kategori', ['kode' => 'cat koag', 'nama' => 'Koagulasi'])
        ->assertCreated()->assertJsonPath('data.kode', 'CAT-KOAG')->json('data.id');
    $this->withToken($token)->putJson("/api/master-laboratorium/kategori/{$k}", ['nama' => 'Hemostasis', 'kode' => 'X'])->assertUnprocessable();
    $this->withToken($token)->patchJson("/api/master-laboratorium/kategori/{$k}/status", ['aktif' => false])->assertOk()->assertJsonPath('data.status', 'nonaktif');
    // Kategori nonaktif tidak bisa dipakai item baru.
    $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload(['kode' => 'K1', 'kategoriId' => $k]))
        ->assertUnprocessable()->assertJsonValidationErrors('kategoriId');
    $this->withToken($token)->getJson('/api/master-laboratorium/kategori')->assertJsonFragment(['kode' => 'CAT-HEM', 'jumlahItem' => 1]);

    $this->withToken($token)->postJson('/api/master-laboratorium/spesimen', ['kode' => 'SPC-PLASMA', 'nama' => 'Plasma', 'snomedCode' => '119361007'])
        ->assertUnprocessable()->assertJsonValidationErrors('snomedCode');
    $this->withToken($token)->postJson('/api/master-laboratorium/spesimen', ['kode' => 'SPC-PLASMA', 'nama' => 'Plasma', 'snomedCode' => '119361006', 'snomedDisplay' => 'Plasma specimen'])
        ->assertCreated()->assertJsonPath('data.snomedCode', '119361006');

    $p = $this->withToken($token)->postJson('/api/master-laboratorium/paket', ['kode' => 'PKT-MCU', 'nama' => 'MCU Dasar', 'estimasiMenit' => 60, 'pemeriksaan' => [$gds, $hb]])
        ->assertCreated()->assertJsonPath('data.pemeriksaan.0.kode', 'KIM-GDS')->json('data.id');
    $this->withToken($token)->patchJson("/api/master-laboratorium/pemeriksaan/{$hb}/status", ['aktif' => false])->assertOk();
    // Item nonaktif yang sudah ada di paket tetap boleh; item nonaktif baru ditolak.
    $this->withToken($token)->putJson("/api/master-laboratorium/paket/{$p}", ['nama' => 'MCU Dasar', 'pemeriksaan' => [$hb, $gds]])->assertOk()
        ->assertJsonPath('data.pemeriksaan.0.kode', 'HEM-HB');
    $this->withToken($token)->postJson('/api/master-laboratorium/paket', ['kode' => 'PKT-2', 'nama' => 'Dua', 'pemeriksaan' => [$hb]])->assertUnprocessable();
    $this->withToken($token)->getJson('/api/master-laboratorium/ringkasan')->assertJsonPath('pemeriksaanAktif', 1)->assertJsonPath('paketPemeriksaan', 1);

    $this->withToken($token)->deleteJson("/api/master-laboratorium/paket/{$p}")->assertStatus(405);
    $this->withToken($token)->getJson('/api/master-laboratorium/opsi')->assertOk()->assertJsonCount(7, 'kategori')->assertJsonCount(1, 'pemeriksaan');
});

it('mengimpor CSV per baris dan mengekspor dengan pengaman formula', function () {
    $token = labToken();
    $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan', labPayload())->assertCreated();

    $res = $this->withToken($token)->postJson('/api/master-laboratorium/pemeriksaan/import', ['rows' => [
        ['baris' => 2, 'kode' => 'hem-hb', 'metode' => 'Fotometri', 'nama' => ''],
        ['baris' => 3, 'kode' => 'KIM-GDS', 'nama' => '=Glukosa', 'kategori' => 'kimia klinik', 'spesimen' => 'SPC-SERUM', 'jenisHasil' => 'Numerik · Kuantitatif', 'waktuMenit' => '45', 'permintaanDokter' => 'Tampil', 'loinc' => '2345-7', 'satuan' => 'mg/dL'],
        ['baris' => 4, 'kode' => 'X', 'nama' => 'Tanpa kategori'],
        ['baris' => 5, 'kode' => 'Y', 'nama' => 'Kategori salah', 'kategori' => 'Tidak Ada', 'spesimen' => 'Serum'],
        ['baris' => 6, 'kode' => 'Z', 'nama' => 'LOINC salah', 'kategori' => 'CAT-KIM', 'spesimen' => 'Serum', 'loinc' => '2345-8'],
        ['baris' => 7, 'kode' => 'HEM-HB', 'metode' => 'Fotometri'],
    ]])->assertOk();
    $res->assertJsonPath('data.dibuat', 1)->assertJsonPath('data.diperbarui', 1)->assertJsonPath('data.tidakBerubah', 1)
        ->assertJsonCount(3, 'data.gagal')->assertJsonPath('data.gagal.1.baris', 5);

    $hb = LabTest::query()->where('kode', 'HEM-HB')->first();
    expect($hb->metode)->toBe('Fotometri')->and($hb->nama)->toBe('Hemoglobin');

    $csv = $this->withToken($token)->get('/api/master-laboratorium/pemeriksaan/ekspor')->assertOk()->streamedContent();
    expect($csv)->toStartWith("\xEF\xBB\xBFkode_internal,nama_pemeriksaan,kategori,spesimen,jenis_hasil")
        ->toContain("KIM-GDS,'=Glukosa,\"Kimia Klinik\",Serum,\"Numerik · Kuantitatif\",,45,Tampil,aktif,2345-7,,mg/dL");
});
