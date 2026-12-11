<?php

use App\Enums\Klinis\KelompokReferensiKlinis;
use App\Enums\UserRole;
use App\Models\ClinicalReference;
use App\Models\User;
use App\Support\Terminology\Loinc;
use App\Support\Terminology\Snomed;
use Database\Seeders\ReferensiKlinisSeeder;

/** Referensi klinis sistem: hanya-baca, kode standar SATUSEHAT (LOINC/UCUM, SNOMED CT, ATC). */
function refKlinisToken(UserRole $role = UserRole::Perawat): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    $user = User::factory()->role($role)->create(['username' => 'rk_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');

    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

beforeEach(fn () => $this->seed(ReferensiKlinisSeeder::class));

it('mengisi kode standar yang valid dan aman diulang', function () {
    $this->seed(ReferensiKlinisSeeder::class);
    expect(ClinicalReference::query()->count())->toBe(32);

    ClinicalReference::query()->get()->each(function (ClinicalReference $r) {
        if (! $r->kode_standar) {
            return;
        }
        match ($r->kelompok->sistemKode()) {
            KelompokReferensiKlinis::LOINC => expect(Loinc::isValid($r->kode_standar))->toBeTrue("LOINC {$r->kode_standar}"),
            KelompokReferensiKlinis::SNOMED => expect(Snomed::isConceptId($r->kode_standar))->toBeTrue("SNOMED {$r->kode_standar}"),
            default => null,
        };
        if ($r->kelompok->butuhSatuan()) {
            expect($r->satuan_ucum)->not->toBeNull();
        }
    });
});

it('wajib login dan hanya peran klinis yang boleh membaca', function () {
    $this->getJson('/api/master-referensi-klinis')->assertUnauthorized();
    $this->withToken(refKlinisToken(UserRole::Farmasi))->getJson('/api/master-referensi-klinis')->assertForbidden();
});

it('mencari, memfilter kelompok, dan menampilkan kesiapan SATUSEHAT', function () {
    $token = refKlinisToken();

    $this->withToken($token)->getJson('/api/master-referensi-klinis?q=nadi')
        ->assertOk()
        ->assertJsonPath('meta.totalData', 1)
        ->assertJsonPath('data.0.kode', '8867-4')
        ->assertJsonPath('data.0.satuSehat.status', 'siap')
        ->assertJsonPath('data.0.satuSehat.coding.system', 'http://loinc.org')
        ->assertJsonPath('data.0.satuSehat.fhir.category.0.coding.0.code', 'vital-signs')
        ->assertJsonPath('data.0.satuSehat.fhir.valueQuantity.code', '/min')
        ->assertJsonPath('data.0.satuSehat.fhir.valueQuantity.system', 'http://unitsofmeasure.org');

    $this->withToken($token)->getJson('/api/master-referensi-klinis?kelompok=kesadaran&limit=50')
        ->assertJsonPath('meta.totalData', 6)
        ->assertJsonPath('data.0.satuSehat.status', 'perlu_dilengkapi');

    $this->withToken($token)->getJson('/api/master-referensi-klinis?kelompok=triase')
        ->assertJsonPath('data.0.satuSehat.status', 'lokal')
        ->assertJsonPath('data.0.satuSehat.coding', null);

    $this->withToken($token)->getJson('/api/master-referensi-klinis?q=chest')
        ->assertJsonPath('data.0.satuSehat.fhir.bodySite.coding.0.code', '51185008');

    $this->withToken($token)->getJson('/api/master-referensi-klinis/kelompok')
        ->assertOk()->assertJsonCount(6, 'data')
        ->assertJsonFragment(['kode' => 'observasi_vital', 'jumlah' => 10]);

    $this->withToken($token)->getJson('/api/master-referensi-klinis?kelompok=salah')->assertUnprocessable();
});

it('tidak menyediakan endpoint ubah', function () {
    $token = refKlinisToken(UserRole::Admin);
    $id = ClinicalReference::query()->value('id');

    $this->withToken($token)->postJson('/api/master-referensi-klinis', ['kode' => 'x'])->assertStatus(405);
    $this->withToken($token)->deleteJson("/api/master-referensi-klinis/$id")->assertNotFound();
});
