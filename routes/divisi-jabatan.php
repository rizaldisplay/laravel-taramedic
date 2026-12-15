<?php

use App\Http\Controllers\Api\Masterdata\Sdmk\DivisiJabatanController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). {jenis} = divisi | jabatan (sdmk_references.type).
Route::prefix('divisi-jabatan/{jenis}')->whereIn('jenis', ['divisi', 'jabatan'])->group(function () {
    Route::get('/', [DivisiJabatanController::class, 'index'])->middleware('throttle:120,1');
    Route::get('ekspor', [DivisiJabatanController::class, 'ekspor'])->middleware('throttle:20,1');
    Route::post('impor', [DivisiJabatanController::class, 'impor'])->middleware('throttle:20,1');
    Route::post('/', [DivisiJabatanController::class, 'store']);
    // Tidak ada DELETE: nilai jabatan tersimpan pada penempatan SDMK, cukup dinonaktifkan.
    Route::put('{id}', [DivisiJabatanController::class, 'update'])->whereNumber('id');
    Route::put('{id}/status', [DivisiJabatanController::class, 'status'])->whereNumber('id');
});
