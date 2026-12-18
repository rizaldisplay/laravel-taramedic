<?php

use App\Http\Controllers\Api\Persediaan\SaldoBatchController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Persediaan > Saldo & Batch.
Route::prefix('saldo-batch')->group(function () {
    Route::get('/', [SaldoBatchController::class, 'index'])->middleware('throttle:120,1');
    Route::get('reservasi', [SaldoBatchController::class, 'reservasi'])->middleware('throttle:120,1');
    Route::post('blokir', [SaldoBatchController::class, 'blokir']);
    Route::post('buka-blokir', [SaldoBatchController::class, 'bukaBlokir']);
    Route::post('reservasi', [SaldoBatchController::class, 'buatReservasi']);
    Route::post('reservasi/{reservasi}/lepas', [SaldoBatchController::class, 'lepasReservasi'])->whereNumber('reservasi');
});
