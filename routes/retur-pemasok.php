<?php

use App\Http\Controllers\Api\Pengadaan\ReturPemasokController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Keputusan retur di Pusat Persetujuan (/approvals).
Route::prefix('retur-pemasok')->group(function () {
    Route::get('/', [ReturPemasokController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [ReturPemasokController::class, 'opsi']);
    Route::post('/', [ReturPemasokController::class, 'store'])->middleware('throttle:30,1');
    Route::put('{retur}', [ReturPemasokController::class, 'update'])->whereNumber('retur');
    Route::delete('{retur}', [ReturPemasokController::class, 'destroy'])->whereNumber('retur');
    Route::post('{retur}/ajukan', [ReturPemasokController::class, 'ajukan'])->whereNumber('retur')->middleware('throttle:30,1');
    Route::post('{retur}/tarik', [ReturPemasokController::class, 'tarik'])->whereNumber('retur')->middleware('throttle:30,1');
});
