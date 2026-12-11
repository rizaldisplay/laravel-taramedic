<?php

namespace App\Http\Controllers\Api\Masterdata\Farmasi;

use App\Enums\Farmasi\JenisPajak;
use App\Enums\Farmasi\JenisProdukObat;
use App\Enums\Farmasi\JenisReferensiFarmasi;
use App\Enums\Farmasi\KelasProduk;
use App\Enums\Farmasi\PerlakuanPajak;
use App\Enums\Farmasi\RutePemberianObat;
use App\Enums\Masterdata\ProdukObat\StatusFormularium;
use App\Enums\Patient\Penjamin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Farmasi\ListMasterFarmasiRequest;
use App\Http\Requests\Farmasi\SaveReferensiFarmasiRequest;
use App\Http\Resources\Farmasi\ReferensiFarmasiResource;
use App\Models\PharmacyReference;
use App\Services\Farmasi\MasterFarmasiService;
use App\Services\Farmasi\ProdukFarmasiService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ReferensiFarmasiController extends Controller
{
    public function __construct(
        private readonly MasterFarmasiService $service,
        private readonly ProdukFarmasiService $produk,
    ) {}

    /** GET /master-farmasi/ringkasan */
    public function ringkasan(): JsonResponse
    {
        Gate::authorize('viewAny', PharmacyReference::class);

        return response()->json([
            'referensi' => $this->service->ringkasanReferensi(),
            'produk' => $this->produk->ringkasan(),
            'produsen' => $this->service->ringkasanProdusen(),
        ]);
    }

    /** GET /master-farmasi/opsi -> data aktif untuk dropdown + enum */
    public function opsi(): JsonResponse
    {
        Gate::authorize('viewAny', PharmacyReference::class);

        $enum = fn (array $cases) => collect($cases)->map(fn ($c) => ['value' => $c->value, 'label' => method_exists($c, 'label') ? $c->label() : $c->value])->values();

        return response()->json([
            ...$this->service->opsi(),
            'kelas' => $enum(KelasProduk::cases()),
            'jenisProduk' => $enum(JenisProdukObat::cases()),
            'statusFormularium' => $enum(StatusFormularium::cases()),
            'rute' => collect(RutePemberianObat::cases())->map(fn (RutePemberianObat $r) => [
                'value' => $r->value, 'kode' => $r->kode(), 'atc' => $r->atc(),
            ])->values(),
            'penjamin' => $enum(Penjamin::cases()),
            'jenisPajak' => $enum(JenisPajak::cases()),
            'perlakuanPajak' => $enum(PerlakuanPajak::cases()),
            'jenisReferensi' => collect(JenisReferensiFarmasi::cases())->map(fn (JenisReferensiFarmasi $j) => [
                'value' => $j->value, 'label' => $j->label(), 'sistemKode' => $j->sistemKode(),
            ])->values(),
        ]);
    }

    /** GET /master-farmasi/opsi/produk -> produk aktif + satuan untuk form tarif */
    public function opsiProduk(): JsonResponse
    {
        Gate::authorize('viewAny', PharmacyReference::class);

        return response()->json(['data' => $this->service->opsiProduk()]);
    }

    /** GET /master-farmasi/referensi?jenis=&q=&status=&page=&limit= */
    public function index(ListMasterFarmasiRequest $request): JsonResponse
    {
        $p = $this->service->listReferensi(
            JenisReferensiFarmasi::from($request->validated('jenis')),
            $request->term(),
            ['status' => $request->validated('status')],
            $request->pageNumber(),
            $request->perPage(),
        );

        return response()->json([
            'data' => ReferensiFarmasiResource::collection($p->items()),
            'meta' => self::meta($p),
        ]);
    }

    /** POST /master-farmasi/referensi */
    public function store(SaveReferensiFarmasiRequest $request): JsonResponse
    {
        $ref = $this->service->simpanReferensi(null, $request->jenis(), $this->attrs($request), $request->user()?->id);

        return response()->json(['message' => 'Data berhasil ditambahkan.', 'data' => new ReferensiFarmasiResource($ref)], 201);
    }

    /** PUT /master-farmasi/referensi/{referensi} (jenis tidak bisa diubah) */
    public function update(SaveReferensiFarmasiRequest $request, PharmacyReference $referensi): JsonResponse
    {
        $ref = $this->service->simpanReferensi($referensi, $referensi->jenis, $this->attrs($request), $request->user()?->id);

        return response()->json(['message' => 'Perubahan tersimpan.', 'data' => new ReferensiFarmasiResource($ref)]);
    }

    /** PATCH /master-farmasi/referensi/{referensi}/status { aktif } */
    public function status(Request $request, PharmacyReference $referensi): JsonResponse
    {
        Gate::authorize('manage', PharmacyReference::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $ref = $this->service->statusReferensi($referensi, $aktif, $request->user()?->id);

        return response()->json(['message' => $aktif ? 'Data diaktifkan.' : 'Data dinonaktifkan.', 'data' => new ReferensiFarmasiResource($ref)]);
    }

    /** DELETE /master-farmasi/referensi/{referensi} — hanya bila belum dipakai produk */
    public function destroy(Request $request, PharmacyReference $referensi): JsonResponse
    {
        Gate::authorize('manage', PharmacyReference::class);
        $this->service->hapusReferensi($referensi, $request->user()?->id);

        return response()->json(['message' => 'Data dihapus.']);
    }

    /** @return array<string, mixed> */
    private function attrs(SaveReferensiFarmasiRequest $request): array
    {
        $aktif = $request->validated('aktif');

        return [...$request->toAttributes(), ...($aktif === null ? [] : ['is_active' => (bool) $aktif])];
    }

    /** @return array{currentPage:int, perPage:int, totalData:int, lastPage:int} */
    public static function meta(LengthAwarePaginator $p): array
    {
        return ['currentPage' => $p->currentPage(), 'perPage' => $p->perPage(), 'totalData' => $p->total(), 'lastPage' => max(1, $p->lastPage())];
    }
}
