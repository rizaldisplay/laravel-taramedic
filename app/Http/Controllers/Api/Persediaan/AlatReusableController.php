<?php

namespace App\Http\Controllers\Api\Persediaan;

use App\Enums\Persediaan\JenisEventAlat;
use App\Enums\Persediaan\StatusAlat;
use App\Http\Controllers\Controller;
use App\Http\Requests\AlatReusable\AlatRequest;
use App\Http\Requests\AlatReusable\EventAlatRequest;
use App\Http\Requests\AlatReusable\ListAlatRequest;
use App\Http\Resources\AlatReusable\AlatResource;
use App\Models\MedicalAsset;
use App\Services\Persediaan\AlatReusableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Persediaan > Alat Reusable (register MedicalAsset + event lifecycle). */
class AlatReusableController extends Controller
{
    public function __construct(private readonly AlatReusableService $service) {}

    /** GET /alat-reusable -> { data, meta, ringkasan, opsi{status[], jenisEvent[], lokasi[]}, bisaKelola, bisaCatatEvent } */
    public function index(ListAlatRequest $request): JsonResponse
    {
        $p = $this->service->list($request->filter(), $request->pageNumber(), $request->perPage());
        $user = $request->user();

        return response()->json([
            'data' => AlatResource::collection($p->items())->resolve($request),
            'meta' => ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'totalData' => $p->total()],
            'ringkasan' => $this->service->ringkasan(),
            'opsi' => [
                'status' => array_map(fn (StatusAlat $s) => ['value' => $s->value, 'label' => $s->label()], StatusAlat::cases()),
                'jenisEvent' => array_map(fn (JenisEventAlat $j) => ['value' => $j->value, 'label' => $j->label()], JenisEventAlat::manual()),
                'lokasi' => $this->service->opsiLokasi(),
            ],
            'bisaKelola' => $user->can('manage', MedicalAsset::class),
            'bisaCatatEvent' => $user->can('recordEvent', MedicalAsset::class),
        ]);
    }

    /** GET /alat-reusable/{alat} -> alat + historiEvent (100 terbaru) */
    public function show(MedicalAsset $alat): AlatResource
    {
        Gate::authorize('viewAny', MedicalAsset::class);
        $alat->loadCount('events')->load(['events' => fn ($q) => $q->limit(100), 'events.user:id,name']);

        return new AlatResource($alat);
    }

    /** POST /alat-reusable -> alat (201) */
    public function store(AlatRequest $request): JsonResponse
    {
        $alat = $this->service->create($request->kolom(), $request->user());

        return (new AlatResource($alat->loadCount('events')))->response()->setStatusCode(201);
    }

    /** PUT /alat-reusable/{alat} -> alat */
    public function update(AlatRequest $request, MedicalAsset $alat): AlatResource
    {
        return $this->show($this->service->update($alat, $request->kolom(), $request->user()));
    }

    /** POST /alat-reusable/{alat}/event -> alat + historiEvent */
    public function event(EventAlatRequest $request, MedicalAsset $alat): AlatResource
    {
        return $this->show($this->service->catatEvent($alat, $request->kolom(), $request->user()));
    }
}
