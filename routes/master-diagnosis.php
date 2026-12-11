<?php

use App\Http\Controllers\Api\Masterdata\Diagnosis\DiagnosisIcd10Controller;
use Illuminate\Support\Facades\Route;

// Master diagnosis ICD-10 (di dalam grup auth:api). Tidak ada DELETE: kode dirujuk rekam medis,
// cukup dinonaktifkan.
Route::prefix('master-diagnosis')->group(function () {
    Route::get('/', [DiagnosisIcd10Controller::class, 'index'])->middleware('throttle:120,1');
    Route::get('ekspor', [DiagnosisIcd10Controller::class, 'ekspor'])->middleware('throttle:10,1');
    Route::post('/', [DiagnosisIcd10Controller::class, 'store']);
    Route::post('import', [DiagnosisIcd10Controller::class, 'import'])->middleware('throttle:60,1');
    Route::get('{diagnosis}/satusehat', [DiagnosisIcd10Controller::class, 'satusehat'])->whereNumber('diagnosis');
    Route::put('{diagnosis}', [DiagnosisIcd10Controller::class, 'update'])->whereNumber('diagnosis');
    Route::patch('{diagnosis}/status', [DiagnosisIcd10Controller::class, 'status'])->whereNumber('diagnosis');
    Route::patch('{diagnosis}/mapping', [DiagnosisIcd10Controller::class, 'mapping'])->whereNumber('diagnosis');
});
