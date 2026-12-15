<?php

use App\Http\Controllers\Api\Masterdata\Farmasi\ProdukFarmasiController;
use App\Http\Controllers\Api\Masterdata\Farmasi\ProdusenFarmasiController;
use App\Http\Controllers\Api\Masterdata\Farmasi\ReferensiFarmasiController;
use App\Http\Controllers\Api\Masterdata\Farmasi\TarifFarmasiController;
use Illuminate\Support\Facades\Route;

// Master Data Farmasi (di dalam grup auth:api). Produk & tarif memakai tabel yang sama dengan
// /farmasi/produk-obat dan /farmasi/tarif-obat (endpoint lama tetap berjalan).
// Hanya referensi yang bisa dihapus, dan hanya bila belum dipakai produk; selebihnya diarsipkan/dinonaktifkan.
Route::prefix('master-farmasi')->group(function () {
    Route::get('ringkasan', [ReferensiFarmasiController::class, 'ringkasan']);
    Route::get('opsi', [ReferensiFarmasiController::class, 'opsi']);
    Route::get('opsi/produk', [ReferensiFarmasiController::class, 'opsiProduk']);

    Route::get('referensi', [ReferensiFarmasiController::class, 'index'])->name('master-farmasi.referensi.index')->middleware('throttle:120,1');
    Route::post('referensi', [ReferensiFarmasiController::class, 'store']);
    Route::put('referensi/{referensi}', [ReferensiFarmasiController::class, 'update'])->whereNumber('referensi');
    Route::patch('referensi/{referensi}/status', [ReferensiFarmasiController::class, 'status'])->whereNumber('referensi');
    Route::delete('referensi/{referensi}', [ReferensiFarmasiController::class, 'destroy'])->whereNumber('referensi');

    Route::get('produsen', [ProdusenFarmasiController::class, 'index'])->middleware('throttle:120,1');
    Route::post('produsen', [ProdusenFarmasiController::class, 'store']);
    Route::put('produsen/{produsen}', [ProdusenFarmasiController::class, 'update'])->whereNumber('produsen');
    Route::patch('produsen/{produsen}/status', [ProdusenFarmasiController::class, 'status'])->whereNumber('produsen');

    Route::get('produk', [ProdukFarmasiController::class, 'index'])->middleware('throttle:120,1');
    Route::post('produk', [ProdukFarmasiController::class, 'store']);
    Route::get('produk/ekspor', [ProdukFarmasiController::class, 'ekspor'])->middleware('throttle:10,1');
    Route::post('produk/import', [ProdukFarmasiController::class, 'import'])->name('master-farmasi.produk.import')->middleware('throttle:60,1');
    Route::put('produk/{produk}', [ProdukFarmasiController::class, 'update'])->whereNumber('produk');
    Route::patch('produk/{produk}/status', [ProdukFarmasiController::class, 'status'])->whereNumber('produk');
    Route::post('produk/{produk}/kemasan', [ProdukFarmasiController::class, 'kemasan'])->whereNumber('produk');
    Route::patch('produk/{produk}/kemasan/{kemasan}/status', [ProdukFarmasiController::class, 'statusKemasan'])->whereNumber(['produk', 'kemasan']);
    Route::get('produk/{produk}/satusehat', [ProdukFarmasiController::class, 'satusehat'])->whereNumber('produk');

    Route::get('tarif', [TarifFarmasiController::class, 'index'])->middleware('throttle:120,1');
    Route::get('tarif/riwayat', [TarifFarmasiController::class, 'riwayat'])->middleware('throttle:120,1');
    Route::post('tarif', [TarifFarmasiController::class, 'store']);
    Route::get('tarif/ekspor', [TarifFarmasiController::class, 'ekspor'])->middleware('throttle:10,1');
    Route::post('tarif/import', [TarifFarmasiController::class, 'import'])->name('master-farmasi.tarif.import')->middleware('throttle:60,1');
    Route::put('tarif/{tarif}', [TarifFarmasiController::class, 'update'])->whereNumber('tarif');
    Route::patch('tarif/{tarif}/status', [TarifFarmasiController::class, 'status'])->whereNumber('tarif');
});
