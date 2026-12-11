<?php

use App\Http\Controllers\Api\Masterdata\Klinis\ReferensiKlinisController;
use Illuminate\Support\Facades\Route;

// Referensi klinis sistem (di dalam grup auth:api). Hanya-baca; data dari ReferensiKlinisSeeder.
Route::prefix('master-referensi-klinis')->group(function () {
    Route::get('/', [ReferensiKlinisController::class, 'index'])->middleware('throttle:120,1');
    Route::get('kelompok', [ReferensiKlinisController::class, 'kelompok']);
});
