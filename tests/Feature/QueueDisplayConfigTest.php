<?php

use App\Enums\UserRole;
use App\Models\Poli;
use App\Models\User;
use App\Services\SettingsService;

function displayToken(UserRole $role): string
{
    $user = User::factory()->role($role)->create(['username' => 'disp_'.$role->value, 'password' => 'rahasia123']);

    return test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->assertOk()->json('data.authorization.access_token');
}

function displayPayload(array $overrides = []): array
{
    return [
        'unitId' => 'all',
        'displayMode' => 'tv',
        'autoFullScreen' => true,
        'showAudioReminder' => false,
        'contentPanel' => 'none',
        'youtubeUrl' => null,
        'videoMuted' => false,
        'videoVolume' => 30,
        'videoDuckVolume' => 5,
        ...$overrides,
    ];
}

it('serves default config publicly for the TV screen', function () {
    test()->getJson('/api/queue-display/config')
        ->assertOk()
        ->assertJsonPath('data.unitId', 'all')
        ->assertJsonPath('data.displayMode', 'tv')
        ->assertJsonPath('data.autoFullScreen', false)
        ->assertJsonPath('data.showAudioReminder', true)
        ->assertJsonPath('data.showDoctorSchedule', true)
        ->assertJsonPath('data.contentPanel', 'doctor_schedule')
        ->assertJsonPath('data.youtubeUrl', null)
        ->assertJsonPath('data.videoVolume', 25)
        ->assertJsonPath('data.videoDuckVolume', 4)
        ->assertJsonPath('data.unitLabel', 'Semua Unit');
});

it('falls back to all units for an unknown unit', function () {
    test()->getJson('/api/queue-display/config?unit=poli-999')
        ->assertOk()
        ->assertJsonPath('data.unitId', 'all');
});

it('lists active poli as units for logged in staff', function () {
    $active = Poli::query()->create(['kode' => 'PX-1', 'name' => 'Poli Uji', 'is_active' => true]);
    Poli::query()->create(['kode' => 'PX-2', 'name' => 'Poli Nonaktif', 'is_active' => false]);

    test()->getJson('/api/queue-display/units')->assertUnauthorized();

    $units = test()->withToken(displayToken(UserRole::Perawat))
        ->getJson('/api/queue-display/units')
        ->assertOk()
        ->json('data');

    expect($units[0])->toBe(['value' => 'all', 'label' => 'Semua Unit'])
        ->and(collect($units)->pluck('value'))->toContain('poli-'.$active->id)
        ->and(collect($units)->pluck('label'))->not->toContain('Poli Nonaktif');
});

it('lets admin save config per unit and the TV reads it back', function () {
    $poli = Poli::query()->create(['kode' => 'PX-3', 'name' => 'Poli Anak Uji', 'is_active' => true]);
    $unit = 'poli-'.$poli->id;

    test()->withToken(displayToken(UserRole::Admin))
        ->putJson('/api/queue-display/config', displayPayload(['unitId' => $unit]))
        ->assertOk()
        ->assertJsonPath('data.autoFullScreen', true)
        ->assertJsonPath('data.unitLabel', 'Poli Anak Uji');

    test()->getJson("/api/queue-display/config?unit={$unit}")
        ->assertOk()
        ->assertJsonPath('data.autoFullScreen', true)
        ->assertJsonPath('data.showAudioReminder', false)
        ->assertJsonPath('data.showDoctorSchedule', false)
        ->assertJsonPath('data.contentPanel', 'none');

    // Unit lain tidak ikut berubah
    test()->getJson('/api/queue-display/config?unit=all')
        ->assertJsonPath('data.autoFullScreen', false);
});

it('forbids non-admin from saving', function () {
    test()->withToken(displayToken(UserRole::Perawat))
        ->putJson('/api/queue-display/config', displayPayload())
        ->assertForbidden();
});

it('validates the payload', function () {
    test()->withToken(displayToken(UserRole::Admin))
        ->putJson('/api/queue-display/config', displayPayload(['unitId' => 'poli-999', 'displayMode' => 'bioskop']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['unitId', 'displayMode']);
});

it('saves a YouTube playlist panel and normalizes the URL to the embed form', function () {
    test()->withToken(displayToken(UserRole::Admin))
        ->putJson('/api/queue-display/config', displayPayload([
            'contentPanel' => 'youtube',
            'youtubeUrl' => 'https://www.youtube.com/playlist?list=PLabcdefghij123&si=tracking',
            'videoMuted' => true,
        ]))
        ->assertOk()
        ->assertJsonPath('data.contentPanel', 'youtube')
        ->assertJsonPath('data.youtubeUrl', 'https://www.youtube.com/embed/videoseries?list=PLabcdefghij123')
        ->assertJsonPath('data.showDoctorSchedule', false);

    test()->getJson('/api/queue-display/config')
        ->assertJsonPath('data.contentPanel', 'youtube')
        ->assertJsonPath('data.videoMuted', true)
        ->assertJsonPath('data.videoVolume', 30)
        ->assertJsonPath('data.videoDuckVolume', 5);
});

it('rejects a YouTube panel without a valid playlist and a duck volume above normal', function () {
    $token = displayToken(UserRole::Admin);

    test()->withToken($token)
        ->putJson('/api/queue-display/config', displayPayload(['contentPanel' => 'youtube', 'youtubeUrl' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('youtubeUrl');

    foreach (['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://evil.example.com/embed/videoseries?list=PLabcdefghij123', 'javascript:alert(1)'] as $url) {
        test()->withToken($token)
            ->putJson('/api/queue-display/config', displayPayload(['contentPanel' => 'youtube', 'youtubeUrl' => $url]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('youtubeUrl');
    }

    test()->withToken($token)
        ->putJson('/api/queue-display/config', displayPayload(['contentPanel' => 'tv-show', 'videoVolume' => 10, 'videoDuckVolume' => 50]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['contentPanel', 'videoDuckVolume']);
});

it('reads legacy configs that only stored showDoctorSchedule', function () {
    app(SettingsService::class)->set('queue_display_config:all', [
        'displayMode' => 'tv', 'autoFullScreen' => false, 'showAudioReminder' => true, 'showDoctorSchedule' => false,
    ], 'queue_display');

    test()->getJson('/api/queue-display/config')
        ->assertOk()
        ->assertJsonPath('data.contentPanel', 'none')
        ->assertJsonPath('data.showDoctorSchedule', false);
});
