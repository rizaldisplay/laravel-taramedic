<?php

use App\Http\Controllers\Api\Masterdata\UnitPoli\UnitPoliController;
use Illuminate\Support\Facades\Route;

// Gabungkan ke routes/api.php (require atau salin).
Route::prefix('unit-poli')->group(function () {
    Route::get('/', [UnitPoliController::class, 'index'])->middleware('throttle:120,1');
    Route::get('options', [UnitPoliController::class, 'options']);
    Route::get('ekspor', [UnitPoliController::class, 'ekspor'])->middleware('throttle:20,1');
    Route::post('import', [UnitPoliController::class, 'import'])->middleware('throttle:20,1');
    Route::get('petugas-tersedia', [UnitPoliController::class, 'petugasTersedia'])->middleware('throttle:60,1');
    Route::get('{poli}/pengaturan', [UnitPoliController::class, 'pengaturan'])->where('poli', '[0-9]+');
    Route::put('{poli}/pengaturan', [UnitPoliController::class, 'simpanPengaturan'])->where('poli', '[0-9]+');
    Route::post('{poli}/petugas', [UnitPoliController::class, 'tugaskan'])->where('poli', '[0-9]+');
    Route::delete('{poli}/petugas/{user}', [UnitPoliController::class, 'lepas'])->where(['poli' => '[0-9]+', 'user' => '[0-9]+']);
    Route::get('{poli}/keterkaitan', [UnitPoliController::class, 'keterkaitan'])->where('poli', '[0-9]+');
    Route::post('/', [UnitPoliController::class, 'store']);
    // Tidak ada DELETE: unit/poli dirujuk kunjungan dan penempatan, cukup dinonaktifkan.
    Route::put('{poli}', [UnitPoliController::class, 'update'])->where('poli', '[0-9]+');
    Route::put('{poli}/status', [UnitPoliController::class, 'status'])->where('poli', '[0-9]+');
});
