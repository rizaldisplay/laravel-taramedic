<?php

namespace App\Http\Controllers\Api\Registrasi;

use App\Actions\Registrasi\Pasien\ChangePatientStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChangePatientStatusRequest;
use App\Http\Requests\SearchPatientsRequest;
use App\Http\Requests\StorePatientRequest;
use App\Http\Requests\UpdatePatientRequest;
use App\Http\Resources\PatientDetailResource;
use App\Http\Resources\PatientResource;
use App\Http\Resources\PatientSummaryResource;
use App\Models\Patient;
use App\Services\AuditLogService;
use App\Services\PatientService;
use App\Support\Fhir\PatientFhirMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PatientController extends Controller
{
    public function __construct(private readonly PatientService $patients) {}

    /**
     * GET /patients?query=&page=&limit=&status=&jenisKelamin=&urut=
     * -> { data: PatientListItem[], meta, ringkasan }
     */
    public function index(SearchPatientsRequest $request): JsonResponse
    {
        $paginator = $this->patients->search($request->term(), $request->pageNumber(), $request->perPage(), $request->filters());

        return response()->json([
            'data' => PatientSummaryResource::collection($paginator->items()),
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'totalData' => $paginator->total(),
                'lastPage' => max(1, $paginator->lastPage()),
            ],
            'ringkasan' => $this->patients->summaryCounts(),
        ]);
    }

    /**
     * GET /patients/check-nik/{nik}?exceptId= -> { terdaftar: bool, pasien: {id, nomorRM, namaLengkap}|null }
     *
     * Hanya data minimum untuk pesan "NIK sudah terdaftar atas nama ..." dan tombol
     * "gunakan pasien ini" — bukan data lengkap, agar endpoint ini tidak bisa dipakai
     * menarik identitas orang hanya dengan menebak NIK. exceptId: saat ubah data,
     * NIK milik pasien itu sendiri bukan duplikat.
     */
    public function checkNik(Request $request, string $nik): JsonResponse
    {
        Gate::authorize('viewAny', Patient::class);

        $exceptId = $request->validate(['exceptId' => ['nullable', 'integer', 'min:1']])['exceptId'] ?? null;
        $patient = $this->patients->findByNik($nik, $exceptId);

        return response()->json([
            'terdaftar' => $patient !== null,
            'pasien' => $patient ? [
                'id' => $patient->id,
                'nomorRM' => $patient->nomor_rm,
                'namaLengkap' => $patient->nama_lengkap,
            ] : null,
        ]);
    }

    /** POST /patients -> Pendaftaran (201) */
    public function store(StorePatientRequest $request): JsonResponse
    {
        $patient = $this->patients->register($request->toData(), $request->user()?->id);

        return (new PatientResource($patient))->response()->setStatusCode(201);
    }

    /** GET /patients/{patient} -> PatientDetail */
    public function show(Request $request, Patient $patient): PatientDetailResource
    {
        Gate::authorize('view', $patient);

        return new PatientDetailResource($this->patients->detail($patient, $request->user()?->id));
    }

    /** GET /patients/{patient}/summary -> PatientListItem */
    public function summary(Patient $patient): PatientSummaryResource
    {
        Gate::authorize('view', $patient);

        return new PatientSummaryResource($this->patients->summary($patient));
    }

    /** PUT /patients/{patient} -> PatientDetail */
    public function update(UpdatePatientRequest $request, Patient $patient): PatientDetailResource
    {
        $updated = $this->patients->update($patient, $request->toData(), $request->user()?->id);

        return new PatientDetailResource($updated);
    }

    /**
     * GET /patients/{patient}/satusehat -> kesiapan data untuk SATUSEHAT + pratinjau resource FHIR.
     * Pratinjau memuat identitas lengkap, jadi pembukaannya dicatat di audit log.
     */
    public function satusehat(Request $request, Patient $patient, PatientFhirMapper $mapper): JsonResponse
    {
        Gate::authorize('view', $patient);

        AuditLogService::record($request->user()?->id, 'patient.satusehat.view', 'Pratinjau SATUSEHAT pasien dibuka', $request, [
            'patient_id' => $patient->id,
        ], $patient);

        return response()->json([
            'status' => $mapper->status($patient),
            'ihsNumber' => $patient->ihs_number,
            'lastSyncAt' => $patient->satusehat_synced_at?->format('d-m-Y H:i'),
            'nikTerverifikasi' => $patient->nik_verified_at !== null,
            'kendala' => $mapper->missing($patient),
            'peringatan' => $mapper->warnings($patient),
            'resource' => $mapper->toResource($patient),
        ]);
    }

    /** PATCH /patients/{patient}/status { aktif, alasan?, catatan? } -> PatientListItem */
    public function changeStatus(ChangePatientStatusRequest $request, Patient $patient, ChangePatientStatus $action): JsonResponse
    {
        $updated = $action->execute($patient, $request->aktif(), $request->alasan(), $request->catatan(), $request->user()?->id);

        return response()->json([
            'message' => $updated->is_active ? 'Pasien diaktifkan kembali.' : 'Pasien dinonaktifkan. Data rekam medis tetap tersimpan.',
            'data' => new PatientSummaryResource($this->patients->summary($updated)),
        ]);
    }
}
