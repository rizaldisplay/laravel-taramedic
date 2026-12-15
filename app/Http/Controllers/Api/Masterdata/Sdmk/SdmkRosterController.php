<?php

namespace App\Http\Controllers\Api\Masterdata\Sdmk;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sdmk\IdsSdmkRequest;
use App\Http\Requests\Sdmk\ListSdmkRequest;
use App\Http\Requests\Sdmk\RingkasSdmkRequest;
use App\Http\Resources\Sdmk\SdmkListResource;
use App\Models\HealthWorker;
use App\Services\Sdmk\SdmkRosterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Roster "Data SDMK" (Manajemen Klinik → SDMK). Detail lengkap tetap di SdmkController. */
class SdmkRosterController extends Controller
{
    public function __construct(private readonly SdmkRosterService $roster) {}

    /** POST /sdmk/ringkas -> SdmkListItem (201). SDMK draf: identitas lain dilengkapi kemudian. */
    public function store(RingkasSdmkRequest $request): JsonResponse
    {
        Gate::authorize('create', HealthWorker::class);

        $worker = $this->roster->daftarkan($request->ringkas(), $request->user()?->id);

        return $this->item($worker, 201);
    }

    /** PATCH /sdmk/{sdmk}/ringkas -> SdmkListItem */
    public function update(RingkasSdmkRequest $request, HealthWorker $sdmk): JsonResponse
    {
        Gate::authorize('update', $sdmk);

        $this->roster->ubah($sdmk, $request->ringkas(), $request->user()?->id);

        return $this->item($sdmk);
    }

    /** GET /sdmk/data-uji/kandidat -> { data: {id,kodeSdmk,nama,alasan}[] } */
    public function kandidatDataUji(): JsonResponse
    {
        Gate::authorize('manage', HealthWorker::class);

        return response()->json(['data' => $this->roster->kandidatDataUji()]);
    }

    /** PUT /sdmk/data-uji { ids, tandai } -> { diubah } */
    public function tandaiDataUji(IdsSdmkRequest $request): JsonResponse
    {
        Gate::authorize('manage', HealthWorker::class);

        $request->validate(['tandai' => ['required', 'boolean']]);

        return response()->json(['diubah' => $this->roster->tandaiDataUji($request->ids(), $request->boolean('tandai'), $request->user()?->id)]);
    }

    /** DELETE /sdmk/tidak-aktif { ids } -> { dihapus, dilewati[] }  (hanya Superadmin) */
    public function hapusTidakAktif(IdsSdmkRequest $request): JsonResponse
    {
        Gate::authorize('forceDelete', HealthWorker::class);

        return response()->json($this->roster->hapusTidakAktif($request->ids(), $request->user()?->id));
    }

    /** POST /sdmk/berkas/periksa { ids } -> { diperiksa, hilang[] } */
    public function periksaBerkas(IdsSdmkRequest $request): JsonResponse
    {
        Gate::authorize('manage', HealthWorker::class);

        return response()->json($this->roster->periksaBerkas($request->ids()));
    }

    /** GET /sdmk/ekspor?{filter daftar} -> CSV (berisi NIK; diaudit) */
    public function ekspor(ListSdmkRequest $request): StreamedResponse
    {
        Gate::authorize('manage', HealthWorker::class);

        return $this->roster->ekspor($request->filters(), $request->user()?->id);
    }

    private function item(HealthWorker $worker, int $status = 200): JsonResponse
    {
        $w = $this->roster->query([])->whereKey($worker->id)->firstOrFail();

        return response()->json(SdmkListResource::make($w)->resolve(request()), $status);
    }
}
