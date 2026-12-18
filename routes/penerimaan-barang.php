<?php

use App\Http\Controllers\Api\Pengadaan\PenerimaanBarangController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Tidak ada DELETE: draft dibatalkan dengan alasan,
// dokumen yang sudah diposting sudah tercatat di buku besar persediaan.
Route::prefix('penerimaan-barang')->group(function () {
    Route::get('/', [PenerimaanBarangController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [PenerimaanBarangController::class, 'opsi']);
    Route::get('produk', [PenerimaanBarangController::class, 'produk'])->middleware('throttle:120,1');
    Route::post('/', [PenerimaanBarangController::class, 'store'])->middleware('throttle:30,1');
    Route::put('{penerimaan}', [PenerimaanBarangController::class, 'update'])->whereNumber('penerimaan');
    Route::post('{penerimaan}/posting', [PenerimaanBarangController::class, 'posting'])->whereNumber('penerimaan')->middleware('throttle:30,1');
    Route::post('{penerimaan}/batalkan', [PenerimaanBarangController::class, 'batalkan'])->whereNumber('penerimaan')->middleware('throttle:30,1');
});
