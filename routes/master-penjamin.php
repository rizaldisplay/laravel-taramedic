<?php

use App\Http\Controllers\Api\Masterdata\Penjamin\MasterPenjaminController;
use Illuminate\Support\Facades\Route;

// Organisasi > Unit & Poli > Master penjamin (di dalam grup auth:api).
Route::prefix('master-penjamin')->controller(MasterPenjaminController::class)->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store')->middleware('throttle:60,1');
    Route::put('{payer}', 'update')->whereNumber('payer')->middleware('throttle:60,1');
    Route::patch('{payer}/status', 'status')->whereNumber('payer')->middleware('throttle:60,1');
    Route::delete('{payer}', 'destroy')->whereNumber('payer')->middleware('throttle:60,1');
});
