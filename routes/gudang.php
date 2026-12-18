<?php

use App\Http\Controllers\Api\Persediaan\GudangController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Persediaan > Gudang.
Route::prefix('gudang')->group(function () {
    Route::get('/', [GudangController::class, 'index'])->middleware('throttle:120,1');
    Route::post('/', [GudangController::class, 'store']);
    Route::put('{gudang}', [GudangController::class, 'update'])->whereNumber('gudang');
    Route::patch('{gudang}/status', [GudangController::class, 'status'])->whereNumber('gudang');
    Route::delete('{gudang}', [GudangController::class, 'destroy'])->whereNumber('gudang');
});
