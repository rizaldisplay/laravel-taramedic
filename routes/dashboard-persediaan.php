<?php

use App\Http\Controllers\Api\Persediaan\DashboardPersediaanController;
use Illuminate\Support\Facades\Route;

// Di-require di dalam grup auth:api (routes/api.php). Persediaan > Dashboard.
Route::get('dashboard-persediaan', DashboardPersediaanController::class)->middleware('throttle:60,1');
