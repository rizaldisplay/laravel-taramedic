<?php

use App\Http\Controllers\Api\Perangkat\PerangkatPegawaiController;
use Illuminate\Support\Facades\Route;

// Pengaturan > Manajemen Perangkat Pegawai (di dalam grup auth:api; Gate devices.manage).
Route::prefix('perangkat-pegawai')->controller(PerangkatPegawaiController::class)->group(function () {
    Route::get('ringkasan', 'ringkasan');
    Route::get('perangkat', 'perangkat');
    Route::get('sesi', 'sesi');
    Route::get('riwayat-login', 'riwayatLogin');
    Route::get('audit', 'audit');
    Route::delete('sesi/{sesi}', 'akhiriSesi')->whereNumber('sesi')->middleware('throttle:30,1');
    Route::patch('perangkat/{perangkat}/status', 'status')->whereNumber('perangkat')->middleware('throttle:30,1');
});
