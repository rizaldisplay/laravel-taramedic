<?php

use App\Http\Controllers\Api\Persediaan\ItemPersediaanController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Persediaan > Obat dan Alkes & BMHP.
Route::prefix('item-persediaan')->group(function () {
    Route::get('/', [ItemPersediaanController::class, 'index'])->middleware('throttle:120,1');
    Route::patch('{produk}/stok-minimum', [ItemPersediaanController::class, 'stokMinimum'])->whereNumber('produk');
});
