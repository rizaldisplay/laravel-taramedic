<?php

use App\Events\QueueUpdated;
use App\Models\Service;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    foreach (['A' => 'Pasien BPJS', 'B' => 'Pasien Umum', 'C' => 'Pasien Asuransi'] as $code => $name) {
        Service::factory()->create(['code' => $code, 'name' => $name, 'is_active' => true]);
    }
});

it('issues a ticket per penjamin without requiring statusPasien', function (string $penjamin, string $code, string $name) {
    test()->postJson('/api/antrean/daftar', ['jenisPenjamin' => $penjamin])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.service_code', $code)
        ->assertJsonPath('data.service_name', $name)
        ->assertJsonStructure(['data' => ['ticket_number', 'estimated_wait_minutes', 'waiting_count', 'issued_at', 'queue_date']]);
})->with([
    ['BPJS', 'A', 'Pasien BPJS'],
    ['Umum', 'B', 'Pasien Umum'],
    ['Asuransi', 'C', 'Pasien Asuransi'],
    ['Asuransi Lain', 'C', 'Pasien Asuransi'],
]);

it('rejects an unknown penjamin', function () {
    test()->postJson('/api/antrean/daftar', ['jenisPenjamin' => 'Lainnya'])
        ->assertUnprocessable();
});

it('does not leak server paths when the service is unavailable', function () {
    Service::query()->where('code', 'A')->update(['is_active' => false]);

    $response = test()->postJson('/api/antrean/daftar', ['jenisPenjamin' => 'BPJS']);

    expect($response->status())->toBeIn([400, 500])
        ->and($response->json())->not->toHaveKeys(['file', 'line'])
        ->and($response->json('success'))->toBeFalse();
});

it('still returns the issued ticket when the realtime broadcast fails', function () {
    Event::listen(QueueUpdated::class, function () {
        throw new BroadcastException('Reverb tidak berjalan');
    });

    test()->postJson('/api/antrean/daftar', ['jenisPenjamin' => 'Umum'])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.service_code', 'B');
});
