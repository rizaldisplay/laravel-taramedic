<?php

use App\Http\Controllers\Api\Persediaan\TransaksiStokController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Persediaan > Transaksi Stok & Persetujuan Opname.
// Keputusan opname/koreksi/pemusnahan di Pusat Persetujuan (/approvals).
Route::prefix('transaksi-stok')->group(function () {
    Route::get('/', [TransaksiStokController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [TransaksiStokController::class, 'opsi']);
    Route::get('lot', [TransaksiStokController::class, 'lot'])->middleware('throttle:120,1');
    Route::get('produk', [TransaksiStokController::class, 'produk'])->middleware('throttle:120,1');
    Route::get('mutasi', [TransaksiStokController::class, 'mutasi'])->middleware('throttle:120,1');
    Route::post('/', [TransaksiStokController::class, 'store'])->middleware('throttle:30,1');
    Route::put('{dokumen}', [TransaksiStokController::class, 'update'])->whereNumber('dokumen');
    Route::delete('{dokumen}', [TransaksiStokController::class, 'destroy'])->whereNumber('dokumen');
    Route::post('{dokumen}/proses', [TransaksiStokController::class, 'proses'])->whereNumber('dokumen')->middleware('throttle:30,1');
    Route::post('{dokumen}/tarik', [TransaksiStokController::class, 'tarik'])->whereNumber('dokumen')->middleware('throttle:30,1');
});
