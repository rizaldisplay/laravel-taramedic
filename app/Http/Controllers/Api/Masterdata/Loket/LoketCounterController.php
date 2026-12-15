<?php

namespace App\Http\Controllers\Api\Masterdata\Loket;

use App\Http\Controllers\Controller;
use App\Http\Requests\Loket\ChangeLoketStatusRequest;
use App\Http\Requests\Loket\ListLoketRequest;
use App\Http\Requests\Loket\LoketRequest;
use App\Http\Resources\Loket\LoketResource;
use App\Models\Counter;
use App\Services\Loket\LoketCounterService;
use App\Services\Loket\LoketKelolaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LoketCounterController extends Controller
{
    public function __construct(
        private readonly LoketCounterService $service,
        private readonly LoketKelolaService $kelola,
    ) {}

    /** GET /loket-counter?search=&status=&tipe=&page=&perPage= -> { data, meta, ringkasan } */
    public function index(ListLoketRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Counter::class);

        $p = $this->service->list(
            $request->validated('search'),
            $request->validated('status'),
            $request->validated('tipe'),
            $request->pageNumber(),
            $request->perPage(),
        );

        return response()->json([
            'data' => LoketResource::collection($p->items()),
            'meta' => ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'total' => $p->total()],
            'ringkasan' => $this->service->summary(),
        ]);
    }

    /** GET /loket-counter/options -> { tipe } */
    public function options(): JsonResponse
    {
        Gate::authorize('viewAny', Counter::class);

        return response()->json($this->service->options());
    }

    /** POST /loket-counter -> LoketItem (201) */
    public function store(LoketRequest $request): JsonResponse
    {
        Gate::authorize('create', Counter::class);

        $loket = $this->service->register($request->toData(), $request->user()?->id);

        return (new LoketResource($loket))->response()->setStatusCode(201);
    }

    /** PUT /loket-counter/{loket} -> LoketItem */
    public function update(LoketRequest $request, Counter $loket): LoketResource
    {
        Gate::authorize('update', $loket);

        return new LoketResource($this->service->update($loket, $request->toData(), $request->user()?->id));
    }

    /** PUT /loket-counter/{loket}/status  { status } -> LoketItem */
    public function status(ChangeLoketStatusRequest $request, Counter $loket): LoketResource
    {
        Gate::authorize('update', $loket);

        return new LoketResource($this->service->setStatus($loket, $request->status(), $request->user()?->id));
    }

    /** GET /loket-counter/papan -> { data: LoketItem[] (semua + layanan, operator, dilayani hari ini), ringkasan, opsiLayanan } */
    public function papan(): JsonResponse
    {
        Gate::authorize('viewAny', Counter::class);
        $loket = $this->kelola->papan();

        return response()->json([
            'data' => LoketResource::collection($loket),
            'ringkasan' => $this->kelola->ringkasan($loket),
            'opsiLayanan' => $this->kelola->opsiLayanan(),
        ]);
    }

    /** PUT /loket-counter/{loket}/layanan { serviceIds: int[] } -> LoketItem */
    public function layanan(Request $request, Counter $loket): LoketResource
    {
        Gate::authorize('update', $loket);
        $v = $request->validate([
            'serviceIds' => ['present', 'array', 'max:50'],
            'serviceIds.*' => ['integer', 'distinct', Rule::exists('services', 'id')],
        ], ['serviceIds.*.exists' => 'Layanan antrean tidak ditemukan.']);

        $loket = $this->kelola->simpanLayanan($loket, array_map('intval', $v['serviceIds']), $request->user());

        return new LoketResource($loket->load(['poli:id,name', 'claimedBy:id,name']));
    }

    /** PUT /loket-counter/urutan { ids: int[] } -> { message } */
    public function urutan(Request $request): JsonResponse
    {
        Gate::authorize('create', Counter::class);
        $v = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'distinct', Rule::exists('counters', 'id')],
        ]);
        $this->kelola->simpanUrutan(array_map('intval', $v['ids']), $request->user());

        return response()->json(['message' => 'Urutan loket disimpan.']);
    }

    /** POST /loket-counter/{loket}/lepas -> LoketItem (operator dilepas) */
    public function lepas(Request $request, Counter $loket): LoketResource
    {
        Gate::authorize('update', $loket);
        $loket = $this->kelola->lepasOperator($loket, $request->user());

        return new LoketResource($loket->load(['poli:id,name', 'claimedBy:id,name', 'services:id,code,name,is_active']));
    }
}
