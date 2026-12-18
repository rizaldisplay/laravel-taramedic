<?php

namespace App\Http\Controllers\Api\Persediaan;

use App\Http\Controllers\Controller;
use App\Http\Requests\ItemPersediaan\ListItemPersediaanRequest;
use App\Models\DrugProduct;
use App\Models\PharmacyReference;
use App\Models\StockLot;
use App\Services\Persediaan\ItemPersediaanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Logistik & Pengadaan > Persediaan > Obat dan Alkes & BMHP. */
class ItemPersediaanController extends Controller
{
    public function __construct(private readonly ItemPersediaanService $item) {}

    /** GET /item-persediaan?jenis=&kelas=&search=&status=&page=&perPage= -> { data, meta, bisaKelola, bisaArsipkan } */
    public function index(ListItemPersediaanRequest $request): JsonResponse
    {
        [$p, $data] = $this->item->list($request->filter(), $request->pageNumber(), $request->perPage());

        return response()->json([
            'data' => $data,
            'meta' => ['currentPage' => $p->currentPage(), 'lastPage' => max(1, $p->lastPage()), 'perPage' => $p->perPage(), 'totalData' => $p->total()],
            'bisaKelola' => $request->user()->can('manage', StockLot::class),
            // Arsip/aktifkan = status produk di Master Produk (PATCH /master-farmasi/produk/{id}/status).
            'bisaArsipkan' => $request->user()->can('manage', PharmacyReference::class),
        ]);
    }

    /** PATCH /item-persediaan/{produk}/stok-minimum { stokMinimum: int|null } -> baris item */
    public function stokMinimum(Request $request, DrugProduct $produk): JsonResponse
    {
        Gate::authorize('manage', StockLot::class);
        abort_unless(in_array($produk->kelas, ['Obat', 'Alkes', 'BMHP'], true), 404);
        $v = $request->validate(
            ['stokMinimum' => ['present', 'nullable', 'integer', 'min:0', 'max:100000000']],
            ['stokMinimum.integer' => 'Stok minimum harus berupa angka bulat.', 'stokMinimum.min' => 'Stok minimum tidak boleh negatif.',
                'stokMinimum.max' => 'Stok minimum terlalu besar.', 'stokMinimum.present' => 'Stok minimum wajib dikirim (kosongkan untuk tidak dipantau).'],
        );
        $nilai = isset($v['stokMinimum']) && (int) $v['stokMinimum'] > 0 ? (int) $v['stokMinimum'] : null;

        return response()->json($this->item->ubahStokMinimum($produk, $nilai, $request->user()?->id));
    }
}
