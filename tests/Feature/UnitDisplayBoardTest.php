<?php

use App\Enums\UserRole;
use App\Events\QueueDisplayUpdated;
use App\Models\Counter;
use App\Models\Poli;
use App\Models\Service;
use App\Models\User;
use App\Services\QueueManager;
use Illuminate\Support\Facades\Event;

/**
 * Layar monitor per unit (poli): saat dibuka langsung tampil panggilan terakhir
 * & antrean berikutnya unit itu saja.
 */
beforeEach(function () {
    $this->umum = Poli::query()->create(['kode' => 'PU', 'name' => 'Poli Umum', 'is_active' => true]);
    $this->anak = Poli::query()->create(['kode' => 'PA', 'name' => 'Poli Anak', 'is_active' => true]);

    $this->serviceA = Service::factory()->create(['code' => 'A']);
    $this->serviceB = Service::factory()->create(['code' => 'B']);

    $this->loketUmum = Counter::factory()->create(['name' => 'Loket Umum', 'poli_id' => $this->umum->id]);
    $this->loketAnak = Counter::factory()->create(['name' => 'Loket Anak', 'poli_id' => $this->anak->id]);
    $this->loketUmum->services()->attach($this->serviceA);
    $this->loketAnak->services()->attach($this->serviceB);

    $this->manager = app(QueueManager::class);
    foreach (range(1, 3) as $_) {
        $this->manager->issueFromKiosk($this->serviceA);
        $this->manager->issueFromKiosk($this->serviceB);
    }
});

function board(string $unit = 'all')
{
    return test()->getJson('/api/queue-display/board?unit='.$unit)->assertOk();
}

it('shows nothing called yet but already lists the next numbers when the screen opens', function () {
    board('poli-'.test()->umum->id)
        ->assertJsonPath('data.current', null)
        ->assertJsonPath('data.next_queues', ['A001', 'A002', 'A003']);
});

it('keeps each unit screen to its own lokets', function () {
    test()->manager->callNext(test()->loketUmum);
    test()->manager->callNext(test()->loketAnak);

    board('poli-'.test()->umum->id)
        ->assertJsonPath('data.current.ticket_number', 'A001')
        ->assertJsonPath('data.current.counter_name', 'Loket Umum')
        ->assertJsonPath('data.current.unit_id', 'poli-'.test()->umum->id)
        ->assertJsonPath('data.next_queues', ['A002', 'A003']);

    board('poli-'.test()->anak->id)
        ->assertJsonPath('data.current.ticket_number', 'B001')
        ->assertJsonPath('data.next_queues', ['B002', 'B003']);

    // Semua unit: panggilan paling akhir dari loket mana pun
    board('all')->assertJsonPath('data.current.ticket_number', 'B001');
});

it('keeps showing the last number after it is completed, but not after it is skipped', function () {
    $called = test()->manager->callNext(test()->loketUmum);
    test()->manager->complete(test()->manager->startServing($called->ticket));

    board('poli-'.test()->umum->id)
        ->assertJsonPath('data.current.ticket_number', 'A001')
        ->assertJsonPath('data.current.status', 'completed');

    $second = test()->manager->callNext(test()->loketUmum);
    test()->manager->defer($second->ticket);

    // A002 dilewati -> layar kembali ke panggilan valid terakhir (A001)
    board('poli-'.test()->umum->id)->assertJsonPath('data.current.ticket_number', 'A001');
});

it('returns an empty board for a unit without lokets and falls back to all for unknown units', function () {
    $kosong = Poli::query()->create(['kode' => 'PG', 'name' => 'Poli Gigi', 'is_active' => true]);
    test()->manager->callNext(test()->loketUmum);

    board('poli-'.$kosong->id)
        ->assertJsonPath('data.current', null)
        ->assertJsonPath('data.next_queues', []);

    board('poli-999')->assertJsonPath('data.unitId', 'all');
});

it('exposes no patient data on the public board', function () {
    test()->manager->callNext(test()->loketUmum);

    expect(array_keys(board()->json('data.current')))->toEqualCanonicalizing([
        'call_id', 'ticket_number', 'service_name', 'service_code',
        'counter_name', 'counter_code', 'status', 'called_at', 'unit_id',
    ]);
});

it('tags the TV announcement with the loket unit', function () {
    config(['broadcasting.default' => 'log']);
    Event::fake([QueueDisplayUpdated::class]);

    test()->manager->callNext(test()->loketAnak);

    Event::assertDispatched(QueueDisplayUpdated::class,
        fn (QueueDisplayUpdated $e) => $e->announcement['unit_id'] === 'poli-'.test()->anak->id);
});

it('saves the poli of a loket through the master loket API', function () {
    $admin = User::factory()->role(UserRole::Admin)->create(['username' => 'admin_loket', 'password' => 'rahasia123']);
    $token = test()->postJson('/api/auth/login', ['username' => 'admin_loket', 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');

    test()->withToken($token)->putJson('/api/loket-counter/'.test()->loketUmum->id, [
        'code' => test()->loketUmum->code,
        'nama' => 'Loket Umum',
        'tipe' => 'Ruang Poli',
        'poliId' => test()->anak->id,
    ])->assertOk()->assertJsonPath('poliId', test()->anak->id)->assertJsonPath('poliNama', 'Poli Anak');

    test()->withToken($token)->getJson('/api/loket-counter/options')
        ->assertOk()
        ->assertJsonFragment(['value' => test()->anak->id, 'label' => 'Poli Anak']);

    test()->withToken($token)->putJson('/api/loket-counter/'.test()->loketUmum->id, [
        'code' => test()->loketUmum->code, 'nama' => 'Loket Umum', 'tipe' => 'Ruang Poli', 'poliId' => 999,
    ])->assertUnprocessable()->assertJsonValidationErrors('poliId');
});
