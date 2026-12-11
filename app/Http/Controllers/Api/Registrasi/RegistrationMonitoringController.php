<?php

namespace App\Http\Controllers\Api\Registrasi;

use App\Actions\Registrasi\Monitoring\BuildRegistrationMonitoring;
use App\Http\Controllers\Controller;
use App\Models\Patient;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Monitoring Pendaftaran & Kunjungan (tab di Pendaftaran Rawat Jalan). */
class RegistrationMonitoringController extends Controller
{
    public const MAX_HARI = 31;

    /** GET /registration/monitoring?dari=&sampai=&status=&q=&page=&perPage= -> { data, meta, ringkasan } */
    public function __invoke(Request $request, BuildRegistrationMonitoring $monitoring): JsonResponse
    {
        // Memuat identitas pasien: hak yang sama dengan melihat daftar pasien.
        Gate::authorize('viewAny', Patient::class);

        $v = $request->validate([
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'status' => ['nullable', Rule::in(BuildRegistrationMonitoring::STATUS)],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'in:10,25,50'],
        ], ['sampai.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal awal.']);

        $dari = $v['dari'] ?? today()->toDateString();
        $sampai = $v['sampai'] ?? $dari;
        if (CarbonImmutable::parse($dari)->diffInDays(CarbonImmutable::parse($sampai)) >= self::MAX_HARI) {
            return response()->json([
                'success' => false,
                'message' => 'Rentang tanggal maksimal '.self::MAX_HARI.' hari.',
                'error_code' => 'RANGE_TOO_LONG',
                'errors' => ['sampai' => ['Rentang tanggal maksimal '.self::MAX_HARI.' hari.']],
            ], 422);
        }

        $result = $monitoring->execute([
            'dari' => $dari,
            'sampai' => $sampai,
            'status' => $v['status'] ?? null,
            'q' => isset($v['q']) ? trim($v['q']) ?: null : null,
        ]);

        $perPage = (int) ($v['perPage'] ?? 10);
        $total = $result['rows']->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($v['page'] ?? 1), $lastPage);

        return response()->json([
            'data' => $result['rows']->forPage($page, $perPage)->values(),
            'meta' => ['currentPage' => $page, 'perPage' => $perPage, 'totalData' => $total, 'lastPage' => $lastPage],
            'ringkasan' => $result['ringkasan'],
            'periode' => ['dari' => $dari, 'sampai' => $sampai],
        ]);
    }
}
