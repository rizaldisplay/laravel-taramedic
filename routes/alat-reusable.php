<?php

use App\Http\Controllers\Api\Persediaan\AlatReusableController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Persediaan > Alat Reusable. Tanpa DELETE (status rusak/nonaktif).
Route::prefix('alat-reusable')->group(function () {
    Route::get('/', [AlatReusableController::class, 'index'])->middleware('throttle:120,1');
    Route::get('{alat}', [AlatReusableController::class, 'show'])->whereNumber('alat');
    Route::post('/', [AlatReusableController::class, 'store'])->middleware('throttle:60,1');
    Route::put('{alat}', [AlatReusableController::class, 'update'])->whereNumber('alat');
    Route::post('{alat}/event', [AlatReusableController::class, 'event'])->whereNumber('alat')->middleware('throttle:120,1');
});
