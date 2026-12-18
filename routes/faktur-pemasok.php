<?php

use App\Http\Controllers\Api\Pengadaan\FakturPemasokController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). DELETE hanya untuk draft; faktur diposting
// dibatalkan dengan alasan (selama belum ada pembayaran). Pembayaran dicatat di routes/pembayaran-pemasok.php.
Route::prefix('faktur-pemasok')->group(function () {
    Route::get('/', [FakturPemasokController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [FakturPemasokController::class, 'opsi']);
    Route::post('/', [FakturPemasokController::class, 'store'])->middleware('throttle:30,1');
    Route::put('{faktur}', [FakturPemasokController::class, 'update'])->whereNumber('faktur');
    Route::delete('{faktur}', [FakturPemasokController::class, 'destroy'])->whereNumber('faktur');
    Route::post('{faktur}/posting', [FakturPemasokController::class, 'posting'])->whereNumber('faktur')->middleware('throttle:30,1');
    Route::post('{faktur}/batalkan', [FakturPemasokController::class, 'batalkan'])->whereNumber('faktur')->middleware('throttle:30,1');
});
