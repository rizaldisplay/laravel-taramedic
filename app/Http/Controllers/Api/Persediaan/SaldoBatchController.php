<?php

namespace App\Http\Controllers\Api\Persediaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaldoBatch\ListSaldoRequest;
use App\Http\Requests\SaldoBatch\LotRequest;
use App\Http\Resources\SaldoBatch\ReservasiResource;
use App\Models\StockLot;
use App\Models\StockReservation;
use App\Services\Persediaan\SaldoBatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Persediaan > Saldo & Batch. */
class SaldoBatchController extends Controller
{
    public function __construct(private readonly SaldoBatchService $saldo) {}

    /** GET /saldo-batch?search=&gudang=&saldoNol=&page=&perPage= -> { data, meta, gudang[], bisaKelola } */
    public function index(ListSaldoRequest $request): JsonResponse
    {
        [$p, $data] = $this->saldo->list($request->filter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => $data,
            'meta' => $this->meta($p),
            'gudang' => $this->saldo->opsiGudang(),
            'bisaKelola' => $request->user()->can('manage', StockLot::class),
        ]);
    }

    /** GET /saldo-batch/reservasi?page=&perPage= -> { data, meta } (aktif dulu, terbaru dulu) */
    public function reservasi(ListSaldoRequest $request): JsonResponse
    {
        $p = $this->saldo->reservasi($request->pageNumber(), $request->perPage());

        return response()->json(['data' => ReservasiResource::collection($p->items())->resolve($request), 'meta' => $this->meta($p)]);
    }

    /** POST /saldo-batch/blokir { kunci lot, alasan } -> baris lot */
    public function blokir(LotRequest $request): JsonResponse
    {
        return response()->json($this->saldo->ubahBlokir($request->kunci(), true, $request->validated('alasan'), $request->user()?->id));
    }

    /** POST /saldo-batch/buka-blokir { kunci lot, alasan } -> baris lot */
    public function bukaBlokir(LotRequest $request): JsonResponse
    {
        return response()->json($this->saldo->ubahBlokir($request->kunci(), false, $request->validated('alasan'), $request->user()?->id));
    }

    /** POST /saldo-batch/reservasi { kunci lot, jumlah, referensiTipe, referensiKode, catatan? } -> reservasi (201) */
    public function buatReservasi(LotRequest $request): JsonResponse
    {
        $r = $this->saldo->buatReservasi($request->kunci(), $request->reservasi(), $request->user()?->id);

        return (new ReservasiResource($r))->response()->setStatusCode(201);
    }

    /** POST /saldo-batch/reservasi/{reservasi}/lepas { alasan } -> reservasi */
    public function lepasReservasi(Request $request, StockReservation $reservasi): ReservasiResource
    {
        Gate::authorize('manage', StockLot::class);
        $v = $request->validate(['alasan' => ['required', 'string', 'min:5', 'max:500']], [
            'alasan.required' => 'Alasan wajib diisi.', 'alasan.min' => 'Alasan minimal 5 karakter.', 'alasan.max' => 'Alasan maksimal 500 karakter.',
        ]);

        return new ReservasiResource($this->saldo->lepasReservasi($reservasi, trim($v['alasan']), $request->user()?->id));
    }

    private function meta($p): array
    {
        return ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'totalData' => $p->total()];
    }
}
