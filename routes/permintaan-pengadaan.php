<?php

use App\Http\Controllers\Api\Pengadaan\PermintaanPengadaanController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Keputusan diambil di Pusat Persetujuan (/approvals).
Route::prefix('permintaan-pengadaan')->group(function () {
    Route::get('/', [PermintaanPengadaanController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [PermintaanPengadaanController::class, 'opsi']);
    Route::get('produk', [PermintaanPengadaanController::class, 'produk'])->middleware('throttle:120,1');
    Route::post('/', [PermintaanPengadaanController::class, 'store'])->middleware('throttle:30,1');
    Route::put('{permintaan}', [PermintaanPengadaanController::class, 'update'])->whereNumber('permintaan');
    Route::delete('{permintaan}', [PermintaanPengadaanController::class, 'destroy'])->whereNumber('permintaan');
    Route::post('{permintaan}/ajukan', [PermintaanPengadaanController::class, 'ajukan'])->whereNumber('permintaan')->middleware('throttle:30,1');
    Route::post('{permintaan}/tarik', [PermintaanPengadaanController::class, 'tarik'])->whereNumber('permintaan')->middleware('throttle:30,1');
});
