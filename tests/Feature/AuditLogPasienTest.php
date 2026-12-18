<?php

use App\Enums\UserRole;
use App\Events\VisitRegistered;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Jejak audit data pasien & kunjungan di tabel audit_logs (bukan hanya log aplikasi),
 * dengan subject agar riwayat satu data bisa ditelusuri.
 */
function auditLogin(UserRole $role = UserRole::Perawat): array
{
    $user = User::factory()->role($role)->create(['username' => 'audit_'.$role->value, 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');

    return [$user, $token];
}

function auditPayload(array $overrides = []): array
{
    Http::fake();
    Cache::put('regions:provinces:all', [['code' => '32', 'name' => 'Jawa Barat']]);
    Cache::put('regions:regencies:32', [['code' => '32.01', 'name' => 'Kab. Bogor']]);
    Cache::put('regions:districts:32.01', [['code' => '32.01.01', 'name' => 'Cibinong']]);
    Cache::put('regions:villages:32.01.01', [['code' => '32.01.01.2001', 'name' => 'Pakansari']]);

    return [
        'jenisIdentitas' => 'NIK',
        'nik' => '3201010101990001',
        'namaLengkap' => 'Siti Aminah',
        'tanggalLahir' => '1995-04-12',
        'jenisKelamin' => 'Perempuan',
        'alamatLengkap' => 'Jl. Melati 1',
        'provinsi' => '32', 'kabupatenKota' => '32.01', 'kecamatan' => '32.01.01', 'desaKelurahan' => '32.01.01.2001',
        'nomorHP' => '081234567890',
        'kewarganegaraan' => 'WNI',
        ...$overrides,
    ];
}

it('records patient registration, update and full-data view in audit_logs with the patient as subject', function () {
    [$user, $token] = auditLogin();

    $id = test()->withToken($token)->postJson('/api/patients', auditPayload())->assertCreated()->json('id');
    $patient = Patient::findOrFail($id);

    test()->withToken($token)->putJson("/api/patients/{$id}", auditPayload([
        'namaLengkap' => 'Siti Aminah Lestari',
        'nik' => '3201010101990002',
    ]))->assertOk();

    test()->withToken($token)->getJson("/api/patients/{$id}")->assertOk();

    $logs = AuditLog::untuk($patient)->orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['patient.create', 'patient.update', 'patient.view'])
        ->and($logs->pluck('user_id')->unique()->all())->toBe([$user->id]);

    $ubah = $logs[1]->payload;
    expect($ubah['changed_fields'])->toContain('nama_lengkap', 'nik')
        ->and($ubah['perubahan']['nama_lengkap'])->toBe(['sebelum' => 'Siti Aminah', 'sesudah' => 'Siti Aminah Lestari'])
        // Nomor identitas disamarkan, bukan disimpan utuh.
        ->and($ubah['perubahan']['nik']['sebelum'])->toBe('3201••••••••0001')
        ->and($ubah['perubahan']['nik']['sesudah'])->toBe('3201••••••••0002')
        ->and(json_encode($ubah))->not->toContain('3201010101990002');
});

it('does not write an update entry when nothing changed', function () {
    [, $token] = auditLogin();
    $id = test()->withToken($token)->postJson('/api/patients', auditPayload())->assertCreated()->json('id');

    test()->withToken($token)->putJson("/api/patients/{$id}", auditPayload())->assertOk();

    expect(AuditLog::where('action', 'patient.update')->count())->toBe(0);
});

it('links patient status changes to the patient', function () {
    [, $token] = auditLogin(UserRole::Admin);
    $id = test()->withToken($token)->postJson('/api/patients', auditPayload())->assertCreated()->json('id');

    test()->withToken($token)->patchJson("/api/patients/{$id}/status", ['aktif' => false, 'alasan' => 'duplikat'])->assertOk();

    expect(AuditLog::untuk(Patient::findOrFail($id))->where('action', 'patient.deactivate')->exists())->toBeTrue();
});

it('records visit registration with the visit as subject', function () {
    $visit = (new Visit)->forceFill([
        'id' => 77, 'nomor_kunjungan' => 'KJ20261218-0001', 'patient_id' => 5, 'poli_id' => 1, 'doctor_id' => 2,
        'penjamin' => 'Umum', 'ticket_id' => null, 'visit_date' => '2026-12-18', 'registered_at' => '2026-12-18 08:00:00',
    ]);
    $visit->syncOriginal();

    VisitRegistered::dispatch($visit, null);

    $log = AuditLog::where('action', 'visit.create')->sole();
    expect($log->subject_type)->toBe(Visit::class)
        ->and($log->subject_id)->toBe(77)
        ->and($log->payload['patient_id'])->toBe(5)
        ->and($log->payload['penjamin'])->toBe('Umum');
});
