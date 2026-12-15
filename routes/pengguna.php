<?php

use App\Http\Controllers\Api\Pengguna\PenggunaController;
use Illuminate\Support\Facades\Route;

// Pengguna & Hak Akses (di dalam grup auth:api, khusus admin lewat UserPolicy).
// Tidak ada DELETE: akun hanya dinonaktifkan agar jejak audit tetap utuh.
Route::prefix('pengguna')->group(function () {
    Route::get('/', [PenggunaController::class, 'index'])->middleware('throttle:120,1');
    Route::get('opsi', [PenggunaController::class, 'opsi']);
    Route::put('{pengguna}/akses', [PenggunaController::class, 'akses'])->whereNumber('pengguna');
    Route::patch('{pengguna}/status', [PenggunaController::class, 'status'])->whereNumber('pengguna');
});
