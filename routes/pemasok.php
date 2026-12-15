<?php

use App\Http\Controllers\Api\Pengadaan\PemasokController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Pemasok tidak dihapus (arsip = nonaktif).
Route::prefix('pemasok')->group(function () {
    Route::get('/', [PemasokController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [PemasokController::class, 'opsi']);
    Route::post('/', [PemasokController::class, 'store']);
    Route::put('{pemasok}', [PemasokController::class, 'update'])->whereNumber('pemasok');
    Route::patch('{pemasok}/status', [PemasokController::class, 'status'])->whereNumber('pemasok');

    Route::prefix('mapping')->group(function () {
        Route::get('/', [PemasokController::class, 'mappingIndex'])->middleware('throttle:120,1');
        Route::get('produk', [PemasokController::class, 'produk'])->middleware('throttle:120,1');
        Route::get('ekspor', [PemasokController::class, 'mappingEkspor'])->middleware('throttle:20,1');
        Route::post('/', [PemasokController::class, 'mappingStore']);
        Route::put('{mapping}', [PemasokController::class, 'mappingUpdate'])->whereNumber('mapping');
        Route::delete('{mapping}', [PemasokController::class, 'mappingDestroy'])->whereNumber('mapping');
    });
});
