<?php

use App\Enums\UserRole;
use App\Models\Counter;
use App\Models\User;

function apiUser(UserRole $role = UserRole::Perawat): User
{
    return User::factory()->role($role)->create([
        'username' => 'user_'.$role->value,
        'password' => 'rahasia123',
    ]);
}

function loginToken(User $user): string
{
    return test()->postJson('/api/auth/login', [
        'username' => $user->username,
        'password' => 'rahasia123',
    ])->assertOk()->json('data.authorization.access_token');
}

it('logs in without 2FA and returns the frontend role', function () {
    $user = apiUser(UserRole::Dokter);

    test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])
        ->assertOk()
        ->assertJsonPath('data.user.role', 'dokter')
        ->assertJsonPath('data.user.roles', ['dokter'])
        ->assertJsonStructure(['data' => ['authorization' => ['access_token', 'refresh_token']]]);
});

it('rejects clinic data endpoints without a token', function (string $method, string $uri) {
    test()->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/api/patients'],
    ['GET', '/api/sdmk'],
    ['GET', '/api/unit-poli'],
    ['GET', '/api/farmasi/tarif-obat'],
    ['GET', '/api/regions/provinces'],
    ['GET', '/api/counter/1/data'],
]);

it('serves /auth/me with a JWT', function () {
    $user = apiUser(UserRole::Farmasi);

    test()->withToken(loginToken($user))
        ->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.username', $user->username)
        ->assertJsonPath('data.role', 'farmasi');
});

it('forbids admin-only routes for other roles', function () {
    test()->withToken(loginToken(apiUser(UserRole::Perawat)))
        ->getJson('/api/admin/dashboard-stats')
        ->assertForbidden();
});

it('allows admin-only routes for admin', function () {
    test()->withToken(loginToken(apiUser(UserRole::Admin)))
        ->getJson('/api/admin/dashboard-stats')
        ->assertOk();
});

it('registers tarif obat routes', function () {
    test()->withToken(loginToken(apiUser(UserRole::Admin)))
        ->getJson('/api/farmasi/tarif-obat')
        ->assertOk();
});

it('derives a unique username when the NAVA panel creates a user without one', function () {
    $first = User::query()->create(['name' => 'A', 'email' => 'siti@klinik.test', 'password' => 'x', 'role' => UserRole::Perawat]);
    $second = User::query()->create(['name' => 'B', 'email' => 'siti@lain.test', 'password' => 'x', 'role' => UserRole::Perawat]);

    expect($first->username)->toBe('siti')
        ->and($second->username)->toBe('siti2');
});

it('rotates tokens through /auth/refresh in the shape the frontend reads', function () {
    $user = apiUser(UserRole::Perawat);
    $login = test()->postJson('/api/auth/login', ['username' => $user->username, 'password' => 'rahasia123'])->assertOk();
    $oldRefresh = $login->json('data.authorization.refresh_token');

    $refreshed = test()->postJson('/api/auth/refresh', ['refresh_token' => $oldRefresh])
        ->assertOk()
        ->assertJsonStructure(['data' => ['authorization' => ['access_token', 'refresh_token']]]);

    expect($refreshed->json('data.authorization.refresh_token'))->not->toBe($oldRefresh);

    // Refresh token lama sudah dicabut (rotasi)
    test()->postJson('/api/auth/refresh', ['refresh_token' => $oldRefresh])->assertUnauthorized();
});

it('serves the counter board for a real counter and 404 for counter 0', function () {
    $token = loginToken(apiUser(UserRole::Admin));
    $counter = Counter::factory()->create();

    test()->withToken($token)->getJson("/api/counter/{$counter->id}/data")
        ->assertOk()
        ->assertJsonStructure(['menunggu', 'terlewati', 'antreanSaatIni', 'daftarAntrean', 'daftarTerlewati']);

    test()->withToken($token)->getJson('/api/counter/0/data')->assertNotFound();
});
