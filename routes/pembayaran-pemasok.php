<?php

use App\Http\Controllers\Api\Pengadaan\PembayaranPemasokController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Keputusan pembayaran di Pusat Persetujuan (/approvals).
// Tidak ada DELETE: draft yang tidak jadi dibayar ditandai dibatalkan.
Route::prefix('pembayaran-pemasok')->group(function () {
    Route::get('/', [PembayaranPemasokController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [PembayaranPemasokController::class, 'opsi']);
    Route::post('/', [PembayaranPemasokController::class, 'store'])->middleware('throttle:30,1');
    Route::put('{pembayaran}', [PembayaranPemasokController::class, 'update'])->whereNumber('pembayaran');
    Route::post('{pembayaran}/ajukan', [PembayaranPemasokController::class, 'ajukan'])->whereNumber('pembayaran')->middleware('throttle:30,1');
    Route::post('{pembayaran}/tarik', [PembayaranPemasokController::class, 'tarik'])->whereNumber('pembayaran')->middleware('throttle:30,1');
    Route::post('{pembayaran}/batalkan', [PembayaranPemasokController::class, 'batalkan'])->whereNumber('pembayaran')->middleware('throttle:30,1');
});
