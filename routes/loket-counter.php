<?php

use App\Http\Controllers\Api\Masterdata\Loket\LoketCounterController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php).
Route::prefix('loket-counter')->group(function () {
    Route::get('/', [LoketCounterController::class, 'index'])->middleware('throttle:120,1');
    Route::get('options', [LoketCounterController::class, 'options']);
    Route::get('papan', [LoketCounterController::class, 'papan'])->middleware('throttle:60,1');
    Route::put('urutan', [LoketCounterController::class, 'urutan'])->middleware('throttle:30,1');
    Route::put('{loket}/layanan', [LoketCounterController::class, 'layanan'])->where('loket', '[0-9]+');
    Route::post('{loket}/lepas', [LoketCounterController::class, 'lepas'])->where('loket', '[0-9]+');
    Route::post('/', [LoketCounterController::class, 'store']);
    // Tidak ada DELETE: nomor loket tercatat pada kunjungan, cukup dinonaktifkan.
    Route::put('{loket}', [LoketCounterController::class, 'update'])->where('loket', '[0-9]+');
    Route::put('{loket}/status', [LoketCounterController::class, 'status'])->where('loket', '[0-9]+');
});
