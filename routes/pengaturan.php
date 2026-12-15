<?php

use App\Http\Controllers\Api\Pengaturan\MetodePembayaranController;
use Illuminate\Support\Facades\Route;

// Pengaturan sistem (di dalam grup auth:api).
Route::prefix('pengaturan')->group(function () {
    Route::get('metode-pembayaran', [MetodePembayaranController::class, 'show']);
    // POST (bukan PUT) karena membawa file multipart.
    Route::post('metode-pembayaran', [MetodePembayaranController::class, 'update'])->middleware('throttle:30,1');
});
