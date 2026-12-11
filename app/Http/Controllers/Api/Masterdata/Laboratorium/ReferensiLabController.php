<?php

namespace App\Http\Controllers\Api\Masterdata\Laboratorium;

use App\Http\Controllers\Controller;
use App\Models\LabCategory;
use App\Models\LabPackage;
use App\Models\LabSpecimen;
use App\Models\LabTest;
use App\Services\Laboratorium\MasterLaboratoriumService;
use App\Support\Terminology\Snomed;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Ringkasan, opsi, kategori, spesimen, dan paket pemeriksaan laboratorium. */
class ReferensiLabController extends Controller
{
    public function __construct(private readonly MasterLaboratoriumService $service) {}

    public function ringkasan(): JsonResponse
    {
        Gate::authorize('viewAny', LabTest::class);

        return response()->json($this->service->ringkasan());
    }

    public function opsi(): JsonResponse
    {
        Gate::authorize('viewAny', LabTest::class);

        return response()->json($this->service->opsi());
    }

    // ------------------------------------------------------------------ kategori

    public function kategori(): JsonResponse
    {
        Gate::authorize('viewAny', LabTest::class);

        return response()->json(['data' => $this->service->daftarKategori()->map(fn (LabCategory $k) => $this->kategoriJson($k))->values()]);
    }

    public function simpanKategori(Request $request, ?LabCategory $kategori = null): JsonResponse
    {
        Gate::authorize('manage', LabTest::class);
        $v = $this->validasi($request, $kategori, [
            'nama' => ['required', 'string', 'max:100'],
            'deskripsi' => ['nullable', 'string', 'max:2000'],
            'urutan' => ['nullable', 'integer', 'between:0,999'],
        ]);
        $k = $this->service->simpanReferensi(LabCategory::class, $kategori, [...$v, 'urutan' => $v['urutan'] ?? $kategori?->urutan ?? 0], $request->user()?->id, 'kategori');

        return response()->json(['message' => $kategori ? 'Kategori diperbarui.' : 'Kategori ditambahkan.', 'data' => $this->kategoriJson($k)], $kategori ? 200 : 201);
    }

    public function statusKategori(Request $request, LabCategory $kategori): JsonResponse
    {
        return $this->ubahStatus($request, $kategori, 'kategori', fn ($m) => $this->kategoriJson($m->loadCount('pemeriksaan')));
    }

    // ------------------------------------------------------------------ spesimen

    public function spesimen(): JsonResponse
    {
        Gate::authorize('viewAny', LabTest::class);

        return response()->json(['data' => $this->service->daftarSpesimen()->map(fn (LabSpecimen $s) => $this->spesimenJson($s))->values()]);
    }

    public function simpanSpesimen(Request $request, ?LabSpecimen $spesimen = null): JsonResponse
    {
        Gate::authorize('manage', LabTest::class);
        $v = $this->validasi($request, $spesimen, [
            'nama' => ['required', 'string', 'max:100'],
            'tabungWadah' => ['nullable', 'string', 'max:150'],
            'volumeMinimal' => ['nullable', 'string', 'max:50'],
            'snomedCode' => ['nullable', 'string', function (string $a, mixed $val, Closure $fail) {
                if (! Snomed::isConceptId((string) $val)) {
                    $fail('Kode SNOMED CT tidak valid (cek digit terakhir).');
                }
            }],
            'snomedDisplay' => ['nullable', 'string', 'max:150'],
        ]);
        $map = ['tabungWadah' => 'tabung_wadah', 'volumeMinimal' => 'volume_minimal', 'snomedCode' => 'snomed_code', 'snomedDisplay' => 'snomed_display'];
        foreach ($map as $api => $kolom) {
            if (array_key_exists($api, $v)) {
                $v[$kolom] = $v[$api];
                unset($v[$api]);
            }
        }
        $s = $this->service->simpanReferensi(LabSpecimen::class, $spesimen, $v, $request->user()?->id, 'spesimen');

        return response()->json(['message' => $spesimen ? 'Spesimen diperbarui.' : 'Spesimen ditambahkan.', 'data' => $this->spesimenJson($s)], $spesimen ? 200 : 201);
    }

    public function statusSpesimen(Request $request, LabSpecimen $spesimen): JsonResponse
    {
        return $this->ubahStatus($request, $spesimen, 'spesimen', fn ($m) => $this->spesimenJson($m->loadCount('pemeriksaan')));
    }

    // ------------------------------------------------------------------ paket

    public function paket(): JsonResponse
    {
        Gate::authorize('viewAny', LabTest::class);

        return response()->json(['data' => $this->service->daftarPaket()->map(fn (LabPackage $p) => $this->paketJson($p))->values()]);
    }

    public function simpanPaket(Request $request, ?LabPackage $paket = null): JsonResponse
    {
        Gate::authorize('manage', LabTest::class);
        $lama = $paket?->pemeriksaan()->pluck('lab_tests.id')->all() ?? [];
        $v = $this->validasi($request, $paket, [
            'nama' => ['required', 'string', 'max:200'],
            'deskripsi' => ['nullable', 'string', 'max:2000'],
            'estimasiMenit' => ['nullable', 'integer', 'between:0,10080'],
            'pemeriksaan' => ['required', 'array', 'min:1', 'max:100'],
            // Item nonaktif hanya boleh bila sudah ada di paket sebelumnya.
            'pemeriksaan.*' => ['integer', 'distinct', function (string $a, mixed $id, Closure $fail) use ($lama) {
                $t = LabTest::query()->find($id);
                if (! $t) {
                    $fail('Item pemeriksaan tidak ditemukan.');
                } elseif (! $t->is_active && ! in_array((int) $id, $lama, true)) {
                    $fail("Item {$t->kode} sudah nonaktif.");
                }
            }],
        ]);
        if (array_key_exists('estimasiMenit', $v)) {
            $v['estimasi_menit'] = $v['estimasiMenit'];
            unset($v['estimasiMenit']);
        }
        $p = $this->service->simpanPaket($paket, $v, $request->user()?->id);

        return response()->json(['message' => $paket ? 'Paket diperbarui.' : 'Paket ditambahkan.', 'data' => $this->paketJson($p)], $paket ? 200 : 201);
    }

    public function statusPaket(Request $request, LabPackage $paket): JsonResponse
    {
        return $this->ubahStatus($request, $paket, 'paket', fn ($m) => $this->paketJson($m->load('pemeriksaan:id,kode,nama,is_active')));
    }

    // ------------------------------------------------------------------ helper

    /**
     * Validasi umum: kode (hanya saat tambah, dinormalkan), status, + aturan khusus.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validasi(Request $request, ?object $lama, array $rules): array
    {
        if (is_string($request->input('kode'))) {
            $request->merge(['kode' => MasterLaboratoriumService::normalKode($request->input('kode')) ?: null]);
        }
        foreach (array_keys($rules) as $k) {
            if (is_string($request->input($k))) {
                $request->merge([$k => trim($request->input($k)) ?: null]);
            }
        }
        $v = $request->validate([
            'kode' => [$lama ? 'prohibited' : 'required', 'string', 'regex:'.MasterLaboratoriumService::POLA_KODE],
            'status' => ['sometimes', Rule::in(['aktif', 'nonaktif'])],
            ...$rules,
        ], ['kode.regex' => 'Kode hanya boleh huruf, angka, titik, strip, garis bawah (maks. 40).']);
        if (isset($v['status'])) {
            $v['aktif'] = $v['status'] === 'aktif';
            unset($v['status']);
        }

        return $v;
    }

    private function ubahStatus(Request $request, object $m, string $jenis, Closure $json): JsonResponse
    {
        Gate::authorize('manage', LabTest::class);
        $aktif = (bool) $request->validate(['aktif' => ['required', 'boolean']])['aktif'];
        $m = $this->service->ubahStatusReferensi($m, $aktif, $request->user()?->id, $jenis);

        return response()->json(['message' => ucfirst($jenis).($aktif ? ' diaktifkan.' : ' dinonaktifkan.'), 'data' => $json($m)]);
    }

    /** @return array<string, mixed> */
    private function kategoriJson(LabCategory $k): array
    {
        return [
            'id' => $k->id, 'kode' => $k->kode, 'nama' => $k->nama, 'deskripsi' => $k->deskripsi, 'urutan' => $k->urutan,
            'jumlahItem' => (int) ($k->pemeriksaan_count ?? 0), 'status' => $k->is_active ? 'aktif' : 'nonaktif',
        ];
    }

    /** @return array<string, mixed> */
    private function spesimenJson(LabSpecimen $s): array
    {
        return [
            'id' => $s->id, 'kode' => $s->kode, 'nama' => $s->nama, 'tabungWadah' => $s->tabung_wadah,
            'volumeMinimal' => $s->volume_minimal, 'snomedCode' => $s->snomed_code, 'snomedDisplay' => $s->snomed_display,
            'jumlahItem' => (int) ($s->pemeriksaan_count ?? 0), 'status' => $s->is_active ? 'aktif' : 'nonaktif',
        ];
    }

    /** @return array<string, mixed> */
    private function paketJson(LabPackage $p): array
    {
        return [
            'id' => $p->id, 'kode' => $p->kode, 'nama' => $p->nama, 'deskripsi' => $p->deskripsi,
            'estimasiMenit' => $p->estimasi_menit, 'status' => $p->is_active ? 'aktif' : 'nonaktif',
            'pemeriksaan' => $p->pemeriksaan->map(fn (LabTest $t) => ['id' => $t->id, 'kode' => $t->kode, 'nama' => $t->nama, 'aktif' => $t->is_active])->values(),
        ];
    }
}
