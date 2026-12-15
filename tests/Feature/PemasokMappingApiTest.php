<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;

/**
 * Logistik & Pengadaan > Pemasok & Mapping (/api/pemasok/*): otorisasi per peran, kode otomatis, arsip
 * (ikut menonaktifkan mapping), mapping ke Master Produk (satuan, duplikat, pemasok/produk aktif), ekspor, audit.
 */
function pmToken(UserRole $role = UserRole::Pengadaan): string
{
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();
    $user = User::factory()->role($role)->create(['username' => 'pm_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->json('data.authorization.access_token');
    app()->forgetInstance('tymon.jwt');
    app()->forgetInstance('tymon.jwt.auth');
    app('auth')->forgetGuards();

    return $token;
}

function pmProduk(array $o = []): DrugProduct
{
    static $n = 0;
    $n++;
    $p = DrugProduct::create([
        'kfa_code' => null, 'kode_lokal' => 'OBT-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'name' => "Amoxicillin {$n}",
        'active_ingredient' => 'Amoxicillin', 'dosage_form' => 'Tablet', 'routes' => [], 'kelas' => 'Obat', 'satuan_dasar' => 'Tablet', ...$o,
    ]);
    DrugProductPackaging::create(['drug_product_id' => $p->id, 'satuan' => 'Box', 'kode' => 'BOX-'.$p->id, 'isi' => 100, 'is_active' => true]);

    return $p;
}

function pmPemasok(array $o = []): Supplier
{
    static $n = 0;
    $n++;

    return Supplier::create(['kode' => 'SUP-T'.$n, 'nama' => "Pemasok {$n}", 'jenis' => 'distributor', 'tempo_hari' => 30, 'is_active' => true, ...$o]);
}

it('membatasi akses per peran', function () {
    $this->getJson('/api/pemasok')->assertUnauthorized();
    $s = pmPemasok();

    $farmasi = pmToken(UserRole::Farmasi);
    $this->withToken($farmasi)->getJson('/api/pemasok')->assertOk()->assertJsonPath('bisaKelola', false);
    $this->withToken($farmasi)->getJson('/api/pemasok/mapping')->assertOk();
    $this->withToken($farmasi)->postJson('/api/pemasok', ['nama' => 'X', 'jenis' => 'pbf', 'tempoHari' => 30])->assertForbidden();
    $this->withToken($farmasi)->patchJson("/api/pemasok/{$s->id}/status", ['status' => 'nonaktif'])->assertForbidden();
    $this->withToken($farmasi)->postJson('/api/pemasok/mapping', [])->assertForbidden();
    $this->withToken($farmasi)->getJson('/api/pemasok/mapping/produk')->assertForbidden();
});

it('menolak peran di luar pengadaan dan farmasi', function () {
    $this->withToken(pmToken(UserRole::Perawat))->getJson('/api/pemasok')->assertForbidden();
});

it('membuat pemasok dengan kode otomatis, memvalidasi kontak, mencari, dan mencatat audit', function () {
    $token = pmToken();

    $this->withToken($token)->postJson('/api/pemasok', ['nama' => 'PT A', 'jenis' => 'lain', 'tempoHari' => 400, 'email' => 'bukan-email', 'telepon' => 'abc'])
        ->assertUnprocessable()->assertJsonValidationErrors(['jenis', 'tempoHari', 'email', 'telepon']);
    $a = $this->withToken($token)->postJson('/api/pemasok', [
        'nama' => 'PT Alkesindo Farma', 'jenis' => 'distributor', 'tempoHari' => 31, 'telepon' => '0812-1121 0076', 'email' => 'Farma@Contoh.ID', 'alamat' => ' ',
    ])->assertCreated()->assertJsonPath('kode', 'SUP-000001')->assertJsonPath('jenisLabel', 'Distributor')
        ->assertJsonPath('email', 'farma@contoh.id')->assertJsonPath('alamat', null)->assertJsonPath('status', 'aktif')->json();
    $this->withToken($token)->postJson('/api/pemasok', ['kode' => 'sup-000001', 'nama' => 'PT B', 'jenis' => 'pbf', 'tempoHari' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['kode']);
    $this->withToken($token)->postJson('/api/pemasok', ['kode' => 'pbf-01', 'nama' => 'PT Novala', 'jenis' => 'produsen', 'tempoHari' => 14])
        ->assertCreated()->assertJsonPath('kode', 'PBF-01');

    $this->withToken($token)->putJson("/api/pemasok/{$a['id']}", ['nama' => 'PT Alkesindo', 'jenis' => 'pbf', 'tempoHari' => 45])
        ->assertUnprocessable()->assertJsonValidationErrors(['kode']);
    $this->withToken($token)->putJson("/api/pemasok/{$a['id']}", ['kode' => 'SUP-000001', 'nama' => 'PT Alkesindo', 'jenis' => 'pbf', 'tempoHari' => 45])
        ->assertOk()->assertJsonPath('tempoHari', 45);

    $this->withToken($token)->getJson('/api/pemasok?search=alkes&sort=nama&dir=desc')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.nama', 'PT Alkesindo')
        ->assertJsonPath('ringkasan', ['total' => 2, 'aktif' => 2, 'nonaktif' => 0]);
    $this->withToken($token)->getJson('/api/pemasok?sort=telepon')->assertUnprocessable();
    expect(AuditLog::whereIn('action', ['supplier.create', 'supplier.update'])->count())->toBe(3);
});

it('mengelola mapping produk: satuan dari master produk, duplikat, pemasok arsip, dan hapus', function () {
    $token = pmToken(UserRole::AdminSistem);
    $s = pmPemasok();
    $p = pmProduk();
    $data = ['pemasokId' => $s->id, 'produkId' => $p->id, 'satuan' => 'box', 'hargaBeli' => 150000.5, 'moq' => 10, 'leadTimeHari' => 3];

    $this->withToken($token)->getJson('/api/pemasok/mapping/produk?search=amox')->assertOk()
        ->assertJsonPath('data.0.satuan', ['Tablet', 'Box']);
    $this->withToken($token)->postJson('/api/pemasok/mapping', [...$data, 'satuan' => 'Botol'])
        ->assertUnprocessable()->assertJsonValidationErrors(['satuan']);
    $m = $this->withToken($token)->postJson('/api/pemasok/mapping', $data)->assertCreated()
        ->assertJsonPath('satuan', 'Box')->assertJsonPath('hargaBeli', 150000.5)->assertJsonPath('kodeProduk', $p->kode_lokal)->json();
    $this->withToken($token)->postJson('/api/pemasok/mapping', [...$data, 'satuan' => 'BOX'])
        ->assertUnprocessable()->assertJsonValidationErrors(['produkId']);
    $this->withToken($token)->postJson('/api/pemasok/mapping', [...$data, 'satuan' => 'Tablet', 'hargaBeli' => 1600])->assertCreated();

    $this->withToken($token)->getJson("/api/pemasok/mapping?pemasokId={$s->id}&sort=hargaBeli&dir=asc")->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.satuan', 'Tablet')->assertJsonPath('ringkasan.aktif', 2);

    // Arsip pemasok menonaktifkan mappingnya; mapping tidak bisa diaktifkan lagi selama pemasok diarsipkan.
    $this->withToken($token)->patchJson("/api/pemasok/{$s->id}/status", ['status' => 'nonaktif'])
        ->assertOk()->assertJsonPath('status', 'nonaktif')->assertJsonPath('mappingDinonaktifkan', 2);
    expect(SupplierProduct::where('is_active', true)->count())->toBe(0);
    $this->withToken($token)->putJson("/api/pemasok/mapping/{$m['id']}", [...$data, 'status' => 'aktif'])
        ->assertUnprocessable()->assertJsonValidationErrors(['pemasokId']);
    $this->withToken($token)->putJson("/api/pemasok/mapping/{$m['id']}", [...$data, 'hargaBeli' => 140000, 'status' => 'nonaktif'])
        ->assertOk()->assertJsonPath('hargaBeli', 140000)->assertJsonPath('pemasokAktif', false);
    $this->withToken($token)->postJson('/api/pemasok/mapping', [...$data, 'satuan' => 'Tablet'])
        ->assertUnprocessable()->assertJsonValidationErrors(['pemasokId']);

    $this->withToken($token)->deleteJson("/api/pemasok/mapping/{$m['id']}")->assertOk();
    expect(SupplierProduct::count())->toBe(1)
        ->and(AuditLog::whereIn('action', ['supplier_product.create', 'supplier_product.update', 'supplier_product.delete', 'supplier.deactivate'])->count())->toBe(5);
});

it('menolak produk nonaktif dan mengekspor mapping tanpa celah rumus', function () {
    $token = pmToken();
    $s = pmPemasok(['nama' => '=HYPERLINK("x")']);
    $nonaktif = pmProduk(['is_active' => false]);
    $p = pmProduk(['name' => 'Paracetamol 500']);

    $this->withToken($token)->postJson('/api/pemasok/mapping', ['pemasokId' => $s->id, 'produkId' => $nonaktif->id, 'satuan' => 'Tablet', 'hargaBeli' => 100])
        ->assertUnprocessable()->assertJsonValidationErrors(['produkId']);
    $this->withToken($token)->postJson('/api/pemasok/mapping', ['pemasokId' => $s->id, 'produkId' => $p->id, 'satuan' => 'Tablet', 'hargaBeli' => 250])->assertCreated();

    $csv = $this->withToken($token)->get('/api/pemasok/mapping/ekspor?search=parasetamol')->assertOk()->streamedContent();
    expect($csv)->not->toContain('Paracetamol 500');
    $csv = $this->withToken($token)->get('/api/pemasok/mapping/ekspor?search=paracetamol')->assertOk()->streamedContent();
    expect($csv)->toContain('Paracetamol 500')->toContain("'=HYPERLINK");
});
