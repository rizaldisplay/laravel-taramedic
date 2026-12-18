<?php

namespace App\Http\Controllers\Api\Pengadaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\FakturPemasok\ListUmurUtangRequest;
use App\Models\SupplierInvoice;
use App\Services\Pengadaan\UmurUtangPemasokService;
use Illuminate\Http\JsonResponse;

/** Logistik & Pengadaan > Pembelian & Pengadaan > Umur Utang Pemasok (laporan hanya-baca atas faktur terbuka). */
class UmurUtangPemasokController extends Controller
{
    public function __construct(private readonly UmurUtangPemasokService $service) {}

    /** GET /umur-utang-pemasok -> { data, meta, ringkasan, posisiPer } */
    public function index(ListUmurUtangRequest $request): JsonResponse
    {
        $posisi = today();
        $f = $request->filter();
        $p = $this->service->list($f, $request->pageNumber(), $request->perPage(), $posisi);

        return response()->json([
            'data' => collect($p->items())->map(function (SupplierInvoice $i) use ($posisi) {
                $terlambat = UmurUtangPemasokService::hariTerlambat($i, $posisi);
                $diproses = $i->alokasiDiproses->sum(fn ($a) => SupplierInvoice::sen($a->jumlah));

                return [
                    'id' => (string) $i->id,
                    'nomor' => $i->nomor,
                    'nomorFaktur' => $i->nomor_faktur,
                    'nomorPenerimaan' => $i->penerimaan?->nomor,
                    'pemasok' => ['id' => (string) $i->supplier_id, 'kode' => $i->supplier?->kode ?? '', 'nama' => $i->supplier?->nama ?? ''],
                    'tanggalFaktur' => $i->tanggal_faktur?->format('Y-m-d'),
                    'jatuhTempo' => $i->jatuh_tempo?->format('Y-m-d'),
                    // > 0 = hari lewat jatuh tempo, 0 = jatuh tempo hari ini, < 0 = sisa hari menuju jatuh tempo.
                    'hariTerlambat' => $terlambat,
                    'rentang' => UmurUtangPemasokService::rentangUntuk($terlambat),
                    'status' => $i->status->value,
                    'statusLabel' => $i->status->label(),
                    'total' => (float) $i->total,
                    'sisa' => $i->sisaSen() / 100,
                    'diproses' => $diproses / 100,
                ];
            })->values(),
            'meta' => [
                'currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()),
                'perPage' => $p->perPage(), 'totalData' => $p->total(),
            ],
            'ringkasan' => $this->service->ringkasan($f, $posisi),
            'posisiPer' => $posisi->toDateString(),
        ]);
    }
}
