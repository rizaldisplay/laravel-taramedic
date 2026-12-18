<?php

namespace App\Http\Controllers\Api\Persediaan;

use App\Http\Controllers\Controller;
use App\Models\MedicalAsset;
use App\Models\StockDocument;
use App\Models\StockLot;
use App\Services\Persediaan\DashboardPersediaanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Persediaan > Dashboard (hanya-baca). */
class DashboardPersediaanController extends Controller
{
    public function __construct(private readonly DashboardPersediaanService $dashboard) {}

    /** GET /dashboard-persediaan -> { ringkasan, stokMenipis, lot, lotKedaluwarsa, persetujuan, alat, aktivitas, diperbaruiPada, bisa* } */
    public function __invoke(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', StockLot::class);
        $user = $request->user();

        return response()->json([
            ...$this->dashboard->ringkasan($user->can('viewAny', MedicalAsset::class)),
            'bisaLihatTransaksi' => $user->can('viewAny', StockDocument::class),
        ]);
    }
}
