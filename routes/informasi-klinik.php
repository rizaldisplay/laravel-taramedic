<?php

use App\Http\Controllers\Api\InformasiKlinik\InformasiKlinikController;
use Illuminate\Support\Facades\Route;

// Manajemen Klinik > Informasi Klinik (di dalam grup auth:api; Gate clinic-info.manage).
Route::prefix('informasi-klinik')->controller(InformasiKlinikController::class)->group(function () {
    Route::get('/', 'show');
    // POST (bukan PUT) karena membawa file logo multipart.
    Route::post('profil', 'profil')->middleware('throttle:30,1');
    Route::put('teks-berjalan', 'teksBerjalan')->middleware('throttle:60,1');
    Route::post('informasi', 'store')->middleware('throttle:60,1');
    Route::put('informasi/{informasi}', 'update')->middleware('throttle:60,1');
    Route::delete('informasi/{informasi}', 'destroy')->middleware('throttle:60,1');
});
