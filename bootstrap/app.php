<?php

use App\Http\Middleware\CheckRole;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureSessionActive;
use App\Http\Middleware\IdentifikasiPerangkatPublik;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // $middleware->trustProxies(at: '*');
        $middleware->redirectGuestsTo('/login');

        $middleware->alias([
            'role' => CheckRole::class,
            'perangkat.publik' => IdentifikasiPerangkatPublik::class,
        ]);

        // Akun nonaktif / sesi perangkat yang diakhiri: token JWT lama ditolak di semua route API.
        $middleware->api(append: [EnsureAccountActive::class, EnsureSessionActive::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
