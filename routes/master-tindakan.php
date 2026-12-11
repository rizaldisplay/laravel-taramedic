<?php

use App\Http\Controllers\Api\Masterdata\Tindakan\TindakanController;
use Illuminate\Support\Facades\Route;

// Master tindakan (di dalam grup auth:api). Tidak ada DELETE: tindakan dirujuk tagihan & rekam medis.
Route::prefix('master-tindakan')->group(function () {
    Route::get('/', [TindakanController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [TindakanController::class, 'opsi']);
    Route::get('ekspor', [TindakanController::class, 'ekspor'])->middleware('throttle:10,1');
    Route::post('/', [TindakanController::class, 'store']);
    Route::post('import', [TindakanController::class, 'import'])->middleware('throttle:60,1');
    Route::put('{tindakan}', [TindakanController::class, 'update'])->whereNumber('tindakan');
    Route::patch('{tindakan}/status', [TindakanController::class, 'status'])->whereNumber('tindakan');
    Route::get('{tindakan}/riwayat', [TindakanController::class, 'riwayat'])->whereNumber('tindakan');
    Route::get('{tindakan}/satusehat', [TindakanController::class, 'satusehat'])->whereNumber('tindakan');
});
