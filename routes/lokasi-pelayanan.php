<?php

use App\Http\Controllers\Api\Masterdata\Lokasi\LokasiPelayananController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php).
Route::prefix('lokasi-pelayanan')->group(function () {
    Route::get('/', [LokasiPelayananController::class, 'index'])->middleware('throttle:120,1');
    Route::get('options', [LokasiPelayananController::class, 'options']);
    Route::get('pohon', [LokasiPelayananController::class, 'pohon'])->middleware('throttle:60,1');
    Route::get('ekspor', [LokasiPelayananController::class, 'ekspor'])->middleware('throttle:20,1');
    Route::post('import', [LokasiPelayananController::class, 'import'])->middleware('throttle:20,1');
    Route::get('{lokasi}/keterkaitan', [LokasiPelayananController::class, 'keterkaitan'])->where('lokasi', '[0-9]+');
    Route::post('/', [LokasiPelayananController::class, 'store']);
    // Tidak ada DELETE: lokasi dirujuk kunjungan, cukup dinonaktifkan.
    Route::put('{lokasi}', [LokasiPelayananController::class, 'update'])->where('lokasi', '[0-9]+');
    Route::put('{lokasi}/status', [LokasiPelayananController::class, 'status'])->where('lokasi', '[0-9]+');
});
