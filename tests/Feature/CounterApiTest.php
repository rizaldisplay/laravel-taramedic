<?php

use App\Enums\QueueTicketStatus;
use App\Enums\UserRole;
use App\Events\QueueDisplayUpdated;
use App\Events\QueueUpdated;
use App\Models\Counter;
use App\Models\QueueTicket;
use App\Models\Service;
use App\Models\User;
use App\Services\QueueManager;
use Database\Seeders\LinkRegistrationCountersSeeder;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Event;

/**
 * Kontroler Pemanggil di Pendaftaran Rawat Jalan: pilih loket, panggil
 * berikutnya, hadir, lewati, panggil terlewati, selesai.
 */
beforeEach(function () {
    $this->service = Service::factory()->create(['code' => 'A', 'name' => 'Pasien BPJS']);
    $this->loket1 = Counter::factory()->create(['name' => 'Loket 1']);
    $this->loket2 = Counter::factory()->create(['name' => 'Loket 2']);
    $this->loket1->services()->attach($this->service);
    $this->loket2->services()->attach($this->service);

    $manager = app(QueueManager::class);
    $this->tickets = collect(range(1, 3))->map(fn () => $manager->issueFromKiosk($this->service)->ticket);

    $user = User::factory()->role(UserRole::Perawat)->create(['username' => 'loket_op', 'password' => 'rahasia123']);
    $this->token = test()->postJson('/api/auth/login', ['username' => 'loket_op', 'password' => 'rahasia123'])
        ->json('data.authorization.access_token');
});

function counterApi(): TestCase
{
    return test()->withToken(test()->token);
}

it('calls the next ticket at the selected loket and shows it only on that loket', function () {
    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")
        ->assertOk()
        ->assertJsonPath('data.ticket_number', 'A001')
        ->assertJsonPath('data.counter_name', 'Loket 1');

    counterApi()->getJson("/api/counter/{$this->loket1->id}/data")
        ->assertJsonPath('antreanSaatIni.nomorAntrean', 'A001')
        ->assertJsonPath('antreanSaatIni.nomorLoket', $this->loket1->id)
        ->assertJsonPath('antreanSaatIni.pemanggilanKe', 1)
        ->assertJsonPath('menunggu', 2);

    // Loket 2 tidak "melihat" nomor milik loket 1 sebagai nomor saat ini
    counterApi()->getJson("/api/counter/{$this->loket2->id}/data")
        ->assertJsonPath('antreanSaatIni', null);

    counterApi()->postJson("/api/counter/{$this->loket2->id}/call-next")
        ->assertOk()
        ->assertJsonPath('data.ticket_number', 'A002');
});

it('calls the ticket the operator picked from the list', function () {
    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next", ['ticket' => $this->tickets[2]->id])
        ->assertOk()
        ->assertJsonPath('data.ticket_number', 'A003');
});

it('blocks a second call until the current number is handled', function () {
    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")->assertOk();

    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'CounterHasActiveTicketException');
});

it('marks hadir, completes, then allows the next call', function () {
    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")->assertOk();
    $ticket = $this->tickets[0];

    counterApi()->patchJson("/api/counter/{$this->loket1->id}/tickets/{$ticket->id}/start-serving")
        ->assertOk()
        ->assertJsonPath('data.status', 'serving');

    counterApi()->getJson("/api/counter/{$this->loket1->id}/data")
        ->assertJsonPath('antreanSaatIni.statusAntrean', 'Sedang Dilayani');

    counterApi()->patchJson("/api/counter/{$this->loket1->id}/tickets/{$ticket->id}/complete")
        ->assertOk()
        ->assertJsonPath('data.status', 'completed');

    counterApi()->getJson("/api/counter/{$this->loket1->id}/data")
        ->assertJsonPath('antreanSaatIni', null);

    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")
        ->assertOk()
        ->assertJsonPath('data.ticket_number', 'A002');
});

it('skips the current number into the terlewati list and calls it back later', function () {
    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")->assertOk();
    $ticket = $this->tickets[0];

    counterApi()->patchJson("/api/counter/{$this->loket1->id}/tickets/{$ticket->id}/defer")
        ->assertOk()
        ->assertJsonPath('data.status', 'waiting');

    counterApi()->getJson("/api/counter/{$this->loket1->id}/data")
        ->assertJsonPath('antreanSaatIni', null)
        ->assertJsonPath('terlewati', 1)
        ->assertJsonPath('daftarTerlewati.0.nomorAntrean', 'A001')
        ->assertJsonPath('menunggu', 2);

    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next-skip")
        ->assertOk()
        ->assertJsonPath('data.ticket_number', 'A001');
});

it('refuses hadir/lewati for a number called at another loket', function () {
    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")->assertOk();
    $ticket = $this->tickets[0];

    counterApi()->patchJson("/api/counter/{$this->loket2->id}/tickets/{$ticket->id}/start-serving")
        ->assertUnprocessable();
    counterApi()->patchJson("/api/counter/{$this->loket2->id}/tickets/{$ticket->id}/defer")
        ->assertUnprocessable();

    expect($ticket->fresh()->status)->toBe(QueueTicketStatus::Called);
});

it('explains when the loket serves no service', function () {
    $empty = Counter::factory()->create(['name' => 'Loket Kosong']);

    counterApi()->postJson("/api/counter/{$empty->id}/call-next")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Loket tidak menangani layanan antrian ini.');
});

it('still succeeds when the realtime broadcast fails', function () {
    Event::listen(QueueUpdated::class, fn () => throw new BroadcastException('Reverb tidak berjalan'));

    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")
        ->assertOk()
        ->assertJsonPath('data.ticket_number', 'A001');

    expect(QueueTicket::query()->where('status', QueueTicketStatus::Called)->count())->toBe(1);
});

it('links registration lokets to kiosk services idempotently', function () {
    Service::factory()->create(['code' => 'B']);
    $loket = Counter::factory()->create(['name' => 'Loket Baru']);

    test()->seed(LinkRegistrationCountersSeeder::class);
    test()->seed(LinkRegistrationCountersSeeder::class);

    expect($loket->services()->pluck('code')->sort()->values()->all())->toBe(['A', 'B']);
});

it('sends exactly one TV announcement per call with a numeric call_id', function () {
    config(['broadcasting.default' => 'log']);
    Event::fake([QueueDisplayUpdated::class]);

    $response = counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")->assertOk();

    $announcements = collect(Event::dispatched(QueueDisplayUpdated::class))
        ->map(fn (array $args) => $args[0]->announcement)
        ->filter();

    expect($announcements)->toHaveCount(1)
        ->and($announcements->first()['call_id'])->toBeInt()
        ->and($announcements->first()['message'])->toBe('Nomor antrian A001, silakan menuju Loket 1.')
        ->and($response->json('data.call_id'))->toBe($announcements->first()['call_id']);
});

it('does not repeat the voice for a double-clicked recall', function () {
    config(['broadcasting.default' => 'log']);
    counterApi()->postJson("/api/counter/{$this->loket1->id}/call-next")->assertOk();
    Event::fake([QueueDisplayUpdated::class]);
    $ticket = $this->tickets[0];

    counterApi()->postJson("/api/counter/{$this->loket1->id}/tickets/{$ticket->id}/recall")->assertOk();
    counterApi()->postJson("/api/counter/{$this->loket1->id}/tickets/{$ticket->id}/recall")->assertOk();

    $announcements = collect(Event::dispatched(QueueDisplayUpdated::class))
        ->map(fn (array $args) => $args[0]->announcement)
        ->filter();

    expect($announcements)->toHaveCount(1);
});
