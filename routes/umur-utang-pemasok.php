<?php

use App\Http\Controllers\Api\Pengadaan\UmurUtangPemasokController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Laporan hanya-baca atas faktur pemasok terbuka.
Route::get('umur-utang-pemasok', [UmurUtangPemasokController::class, 'index'])->middleware('throttle:120,1');
