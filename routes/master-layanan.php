<?php

use App\Http\Controllers\Api\Masterdata\Layanan\LayananController;
use Illuminate\Support\Facades\Route;

// Master layanan klinik (di dalam grup auth:api). Tidak ada DELETE: layanan dirujuk pendaftaran & tagihan.
// Berbeda dengan /services (layanan antrean kiosk).
Route::prefix('master-layanan')->group(function () {
    Route::get('/', [LayananController::class, 'index'])->middleware('throttle:120,1');
    Route::get('ekspor', [LayananController::class, 'ekspor'])->middleware('throttle:10,1');
    Route::post('/', [LayananController::class, 'store']);
    Route::post('import', [LayananController::class, 'import'])->middleware('throttle:60,1');
    Route::put('{layanan}', [LayananController::class, 'update'])->whereNumber('layanan');
    Route::patch('{layanan}/status', [LayananController::class, 'status'])->whereNumber('layanan');
    Route::get('{layanan}/riwayat', [LayananController::class, 'riwayat'])->whereNumber('layanan');
});
