<?php

namespace App\Http\Controllers\Api\Registrasi;

use App\Enums\Appointment\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Appointment\StoreAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Services\Appointment\AppointmentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Penjadwalan kunjungan (FHIR Appointment). */
class AppointmentController extends Controller
{
    public function __construct(private readonly AppointmentService $appointments) {}

    /** GET /appointments/options */
    public function options(): JsonResponse
    {
        Gate::authorize('viewAny', Appointment::class);

        return response()->json($this->appointments->options());
    }

    /** GET /appointments/slots?dokterId=&tanggal= */
    public function slots(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Appointment::class);

        $v = $request->validate([
            'dokterId' => ['required', 'integer'],
            'tanggal' => ['required', 'date_format:Y-m-d', 'after_or_equal:today',
                'before_or_equal:'.now()->addDays(AppointmentService::HORIZON_HARI)->toDateString()],
        ], ['tanggal.after_or_equal' => 'Tanggal tidak boleh sebelum hari ini.']);

        $doctor = Doctor::query()->available()->find($v['dokterId']);
        abort_if($doctor === null, 422, 'Dokter tidak tersedia.');

        return response()->json($this->appointments->slots($doctor, CarbonImmutable::parse($v['tanggal'])));
    }

    /** GET /appointments?tanggal=&status=&q=&page=&perPage= -> { data, meta } */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Appointment::class);

        $v = $request->validate([
            'tanggal' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::enum(AppointmentStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'in:10,25,50'],
        ]);

        $paginator = $this->appointments->list([
            'tanggal' => $v['tanggal'] ?? today()->toDateString(),
            'status' => $v['status'] ?? null,
            'q' => isset($v['q']) ? trim($v['q']) ?: null : null,
        ], (int) ($v['page'] ?? 1), (int) ($v['perPage'] ?? 10));

        return response()->json([
            'data' => AppointmentResource::collection($paginator->items()),
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'totalData' => $paginator->total(),
                'lastPage' => max(1, $paginator->lastPage()),
            ],
        ]);
    }

    /** GET /appointments/ringkasan */
    public function ringkasan(): JsonResponse
    {
        Gate::authorize('viewAny', Appointment::class);

        $r = $this->appointments->ringkasan();

        return response()->json([
            ...$r,
            'hariIni' => AppointmentResource::collection($r['hariIni']),
            'mendatang' => AppointmentResource::collection($r['mendatang']),
        ]);
    }

    /** POST /appointments */
    public function store(StoreAppointmentRequest $request): JsonResponse
    {
        $appointment = $this->appointments->create($request->toData(), $request->user()?->id);

        return (new AppointmentResource($appointment))->response()->setStatusCode(201);
    }

    /** PATCH /appointments/{appointment}/cancel { alasan } */
    public function cancel(Request $request, Appointment $appointment): AppointmentResource
    {
        Gate::authorize('cancel', $appointment);

        $v = $request->validate(['alasan' => ['required', 'string', 'min:3', 'max:255']], [
            'alasan.required' => 'Alasan pembatalan wajib diisi.',
        ]);

        return new AppointmentResource($this->appointments->cancel($appointment, trim($v['alasan']), $request->user()?->id));
    }
}
