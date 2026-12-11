<?php

use App\Http\Controllers\Api\Masterdata\Laboratorium\PemeriksaanLabController;
use App\Http\Controllers\Api\Masterdata\Laboratorium\ReferensiLabController;
use Illuminate\Support\Facades\Route;

// Master laboratorium (di dalam grup auth:api). Tidak ada DELETE: master dirujuk order & hasil lab.
Route::prefix('master-laboratorium')->group(function () {
    Route::get('ringkasan', [ReferensiLabController::class, 'ringkasan']);
    Route::get('opsi', [ReferensiLabController::class, 'opsi']);

    Route::get('pemeriksaan', [PemeriksaanLabController::class, 'index'])->middleware('throttle:120,1');
    Route::get('pemeriksaan/ekspor', [PemeriksaanLabController::class, 'ekspor'])->middleware('throttle:10,1');
    Route::post('pemeriksaan', [PemeriksaanLabController::class, 'store']);
    Route::post('pemeriksaan/import', [PemeriksaanLabController::class, 'import'])->middleware('throttle:60,1');
    Route::put('pemeriksaan/{pemeriksaan}', [PemeriksaanLabController::class, 'update'])->whereNumber('pemeriksaan');
    Route::patch('pemeriksaan/{pemeriksaan}/status', [PemeriksaanLabController::class, 'status'])->whereNumber('pemeriksaan');
    Route::patch('pemeriksaan/{pemeriksaan}/loinc', [PemeriksaanLabController::class, 'loinc'])->whereNumber('pemeriksaan');
    Route::put('pemeriksaan/{pemeriksaan}/rujukan', [PemeriksaanLabController::class, 'rujukan'])->whereNumber('pemeriksaan');
    Route::get('pemeriksaan/{pemeriksaan}/satusehat', [PemeriksaanLabController::class, 'satusehat'])->whereNumber('pemeriksaan');

    foreach (['kategori' => 'Kategori', 'spesimen' => 'Spesimen', 'paket' => 'Paket'] as $uri => $nama) {
        Route::get($uri, [ReferensiLabController::class, $uri]);
        Route::post($uri, [ReferensiLabController::class, 'simpan'.$nama]);
        Route::put("{$uri}/{{$uri}}", [ReferensiLabController::class, 'simpan'.$nama])->whereNumber($uri);
        Route::patch("{$uri}/{{$uri}}/status", [ReferensiLabController::class, 'status'.$nama])->whereNumber($uri);
    }
});
