<?php

use App\Http\Controllers\Api\PerangkatPublik\PerangkatPublikController;
use Illuminate\Support\Facades\Route;

// Pengaturan > Manajemen Perangkat Publik (di dalam grup auth:api; Gate public-devices.manage).
Route::prefix('perangkat-publik')->controller(PerangkatPublikController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('opsi', 'opsi');
    Route::post('/', 'store')->middleware('throttle:30,1');
    Route::post('permintaan/periksa', 'periksa')->middleware('throttle:30,1');
    Route::put('{perangkat}', 'update')->whereNumber('perangkat');
    Route::post('{perangkat}/kode', 'kodeBaru')->whereNumber('perangkat')->middleware('throttle:30,1');
    Route::patch('{perangkat}/status', 'status')->whereNumber('perangkat');
    Route::post('{perangkat}/cabut', 'cabut')->whereNumber('perangkat');
    Route::post('{perangkat}/hubungkan', 'hubungkan')->whereNumber('perangkat')->middleware('throttle:30,1');
});
