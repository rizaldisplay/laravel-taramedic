<?php

use App\Http\Controllers\Api\Masterdata\Radiologi\PemeriksaanRadiologiController;
use App\Http\Controllers\Api\Masterdata\Radiologi\ReferensiRadiologiController;
use Illuminate\Support\Facades\Route;

// Master radiologi (di dalam grup auth:api). Tidak ada DELETE: master dirujuk order & hasil,
// cukup dinonaktifkan.
Route::prefix('master-radiologi')->group(function () {
    Route::get('ringkasan', [ReferensiRadiologiController::class, 'ringkasan']);
    Route::get('opsi', [ReferensiRadiologiController::class, 'opsi']);

    Route::get('referensi', [ReferensiRadiologiController::class, 'index'])->name('master-radiologi.referensi.index')->middleware('throttle:120,1');
    Route::post('referensi', [ReferensiRadiologiController::class, 'store']);
    Route::put('referensi/{referensi}', [ReferensiRadiologiController::class, 'update'])->whereNumber('referensi');
    Route::patch('referensi/{referensi}/status', [ReferensiRadiologiController::class, 'status'])->whereNumber('referensi');

    Route::get('pemeriksaan', [PemeriksaanRadiologiController::class, 'index'])->name('master-radiologi.pemeriksaan.index')->middleware('throttle:120,1');
    Route::post('pemeriksaan', [PemeriksaanRadiologiController::class, 'store']);
    Route::put('pemeriksaan/{pemeriksaan}', [PemeriksaanRadiologiController::class, 'update'])->whereNumber('pemeriksaan');
    Route::patch('pemeriksaan/{pemeriksaan}/status', [PemeriksaanRadiologiController::class, 'status'])->whereNumber('pemeriksaan');
    Route::get('pemeriksaan/{pemeriksaan}/satusehat', [PemeriksaanRadiologiController::class, 'satusehat'])->whereNumber('pemeriksaan');
});
