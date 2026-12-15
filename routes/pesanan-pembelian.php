<?php

use App\Http\Controllers\Api\Pengadaan\PesananPembelianController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Persetujuan PO lewat Pusat Persetujuan (/approvals).
Route::prefix('pesanan-pembelian')->group(function () {
    Route::get('/', [PesananPembelianController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [PesananPembelianController::class, 'opsi']);
    Route::get('produk', [PesananPembelianController::class, 'produk'])->middleware('throttle:120,1');
    Route::post('/', [PesananPembelianController::class, 'store'])->middleware('throttle:30,1');
    Route::put('{pesanan}', [PesananPembelianController::class, 'update'])->whereNumber('pesanan');
    Route::delete('{pesanan}', [PesananPembelianController::class, 'destroy'])->whereNumber('pesanan');
    Route::post('{pesanan}/ajukan', [PesananPembelianController::class, 'ajukan'])->whereNumber('pesanan')->middleware('throttle:30,1');
    Route::post('{pesanan}/tarik', [PesananPembelianController::class, 'tarik'])->whereNumber('pesanan')->middleware('throttle:30,1');
    Route::post('{pesanan}/tutup', [PesananPembelianController::class, 'tutup'])->whereNumber('pesanan')->middleware('throttle:30,1');
});
