<?php

namespace App\Services\Radiologi;

use App\Enums\Radiologi\JenisReferensi;
use App\Enums\Radiologi\KebutuhanKontras;
use App\Models\RadiologyExam;
use App\Models\RadiologyReference;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MasterRadiologiService
{
    private const CARI_REFERENSI = [
        'LOWER(nama) LIKE ?', 'LOWER(kode) LIKE ?', 'LOWER(kode_standar) LIKE ?', 'LOWER(display_standar) LIKE ?',
    ];

    private const CARI_PEMERIKSAAN = [
        'LOWER(nama) LIKE ?', 'LOWER(kode) LIKE ?', 'LOWER(loinc_code) LIKE ?', 'LOWER(loinc_display) LIKE ?',
    ];

    public const EXAM_RELATIONS = ['kategori', 'modalitas', 'lokasiAnatomi', 'bahanKontras', 'updater'];

    /** @param array{status?: ?string} $filters */
    public function listReferensi(JenisReferensi $jenis, string $term, array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        return RadiologyReference::query()
            ->ofJenis($jenis)
            ->with(['parent', 'updater'])
            ->when($term !== '', fn (Builder $q) => $this->search($q, $term, self::CARI_REFERENSI))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->orderBy('urutan')->orderBy('nama')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @param array{status?: ?string, satusehat?: ?string, modalitasId?: ?int, kategoriId?: ?int} $filters */
    public function listPemeriksaan(string $term, array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $q = RadiologyExam::query()->with(self::EXAM_RELATIONS)
            ->when($term !== '', fn (Builder $q) => $this->search($q, $term, self::CARI_PEMERIKSAAN))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->when($filters['modalitasId'] ?? null, fn (Builder $q, int $id) => $q->where('modalitas_id', $id))
            ->when($filters['kategoriId'] ?? null, fn (Builder $q, int $id) => $q->where('kategori_id', $id));

        if (($filters['satusehat'] ?? null) === 'siap') {
            $this->siapSatuSehat($q);
        } elseif (($filters['satusehat'] ?? null) === 'perlu_dilengkapi') {
            $q->whereNot(fn (Builder $w) => $this->siapSatuSehat($w));
        }

        return $q->orderBy('urutan')->orderBy('nama')->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, mixed> */
    public function ringkasan(): array
    {
        $rows = RadiologyReference::query()
            ->selectRaw('jenis, is_active, COUNT(*) as n')
            ->groupBy('jenis', 'is_active')->get();
        $hitung = fn (string $jenis, bool $aktif) => (int) $rows
            ->first(fn ($r) => $r->getRawOriginal('jenis') === $jenis && (bool) $r->is_active === $aktif)?->n;

        $total = RadiologyExam::query()->count();
        $aktif = RadiologyExam::query()->where('is_active', true)->count();
        $siap = $this->siapSatuSehat(RadiologyExam::query()->where('is_active', true))->count();

        return [
            'pemeriksaan' => [
                'total' => $total,
                'aktif' => $aktif,
                'nonaktif' => $total - $aktif,
                'siapSatuSehat' => $siap,
                'perluDilengkapi' => $aktif - $siap,
            ],
            'referensi' => collect(JenisReferensi::cases())->mapWithKeys(function (JenisReferensi $j) use ($hitung) {
                $a = $hitung($j->value, true);
                $n = $hitung($j->value, false);

                return [$j->value => ['total' => $a + $n, 'aktif' => $a, 'nonaktif' => $n]];
            })->all(),
            // Hanya status konfigurasi (boolean), bukan nilainya.
            'satusehatTerkonfigurasi' => filled(config('satusehat.organization_id')) && filled(config('satusehat.client_id')),
        ];
    }

    /** Opsi untuk form pemeriksaan & alat (hanya referensi aktif). @return array<string, mixed> */
    public function opsi(): array
    {
        $refs = RadiologyReference::query()->where('is_active', true)
            ->orderBy('urutan')->orderBy('nama')->get()
            ->groupBy(fn (RadiologyReference $r) => $r->jenis->value);

        $map = fn (JenisReferensi $j) => ($refs[$j->value] ?? collect())->map(fn (RadiologyReference $r) => [
            'id' => $r->id,
            'kode' => $r->kode,
            'nama' => $r->nama,
            'kodeStandar' => $r->kode_standar,
        ])->values();

        return [
            'kategori' => $map(JenisReferensi::Kategori),
            'modalitas' => $map(JenisReferensi::Modalitas),
            'proyeksi' => $map(JenisReferensi::Proyeksi),
            'lokasiAnatomi' => $map(JenisReferensi::LokasiAnatomi),
            'bahanKontras' => $map(JenisReferensi::BahanKontras),
        ];
    }

    /** @param array<string, mixed> $attrs */
    public function simpanReferensi(?RadiologyReference $ref, JenisReferensi $jenis, array $attrs, ?int $userId): RadiologyReference
    {
        $baru = $ref === null;
        $ref ??= new RadiologyReference(['jenis' => $jenis, 'created_by' => $userId, 'is_active' => true]);
        $ref->fill([...$attrs, 'updated_by' => $userId])->save();

        AuditLogService::record($userId, $baru ? 'radiologi.referensi.create' : 'radiologi.referensi.update',
            ($baru ? 'Referensi radiologi ditambahkan: ' : 'Referensi radiologi diubah: ').$jenis->label(), null,
            ['id' => $ref->id, 'jenis' => $jenis->value, 'kode' => $ref->kode]);

        return $ref->load(['parent', 'updater']);
    }

    public function statusReferensi(RadiologyReference $ref, bool $aktif, ?int $userId): RadiologyReference
    {
        if (! $aktif) {
            $dipakai = $this->dipakaiPemeriksaanAktif($ref);
            if ($dipakai > 0) {
                throw ValidationException::withMessages([
                    'aktif' => "Masih dipakai {$dipakai} pemeriksaan aktif. Ubah atau nonaktifkan pemeriksaan tersebut terlebih dahulu.",
                ]);
            }
            if ($ref->jenis === JenisReferensi::Modalitas
                && RadiologyReference::query()->ofJenis(JenisReferensi::Alat)->where('parent_id', $ref->id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['aktif' => 'Masih ada alat aktif dengan modalitas ini.']);
            }
        }

        $ref->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
        AuditLogService::record($userId, 'radiologi.referensi.status', 'Status referensi radiologi diubah', null,
            ['id' => $ref->id, 'aktif' => $aktif]);

        return $ref->load(['parent', 'updater']);
    }

    /** @param array<string, mixed> $attrs */
    public function simpanPemeriksaan(?RadiologyExam $exam, array $attrs, ?int $userId, ?bool $aktif = null): RadiologyExam
    {
        $baru = $exam === null;
        $exam ??= new RadiologyExam(['created_by' => $userId, 'is_active' => true]);

        // Satu transaksi: bila saklar "Aktif" ditolak, perubahan lain ikut batal.
        DB::transaction(function () use ($exam, $attrs, $userId, $aktif) {
            $exam->fill([...$attrs, 'updated_by' => $userId])->save();
            if ($aktif !== null && $aktif !== $exam->is_active) {
                $this->statusPemeriksaan($exam->load(self::EXAM_RELATIONS), $aktif, $userId);
            }
        });

        AuditLogService::record($userId, $baru ? 'radiologi.pemeriksaan.create' : 'radiologi.pemeriksaan.update',
            $baru ? 'Pemeriksaan radiologi ditambahkan' : 'Pemeriksaan radiologi diubah', null,
            ['id' => $exam->id, 'kode' => $exam->kode, 'loinc' => $exam->loinc_code]);

        return $exam->load(self::EXAM_RELATIONS);
    }

    public function statusPemeriksaan(RadiologyExam $exam, bool $aktif, ?int $userId): RadiologyExam
    {
        if ($aktif) {
            $nonaktif = collect([$exam->kategori, $exam->modalitas, $exam->lokasiAnatomi, $exam->bahanKontras])
                ->filter()->reject(fn (RadiologyReference $r) => $r->is_active);
            if ($nonaktif->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'aktif' => 'Referensi berikut nonaktif: '.$nonaktif->map(fn ($r) => $r->nama)->implode(', ').'. Aktifkan atau ganti terlebih dahulu.',
                ]);
            }
        }

        $exam->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
        AuditLogService::record($userId, 'radiologi.pemeriksaan.status', 'Status pemeriksaan radiologi diubah', null,
            ['id' => $exam->id, 'aktif' => $aktif]);

        return $exam->load(self::EXAM_RELATIONS);
    }

    private function dipakaiPemeriksaanAktif(RadiologyReference $ref): int
    {
        $aktif = RadiologyExam::query()->where('is_active', true);

        return match ($ref->jenis) {
            JenisReferensi::Kategori => $aktif->where('kategori_id', $ref->id)->count(),
            JenisReferensi::Modalitas => $aktif->where('modalitas_id', $ref->id)->count(),
            JenisReferensi::LokasiAnatomi => $aktif->where('lokasi_anatomi_id', $ref->id)->count(),
            JenisReferensi::BahanKontras => $aktif->where('bahan_kontras_id', $ref->id)->count(),
            // proyeksi_ids berupa JSON: disaring di PHP agar sama di PostgreSQL & SQLite.
            JenisReferensi::Proyeksi => $aktif->whereNotNull('proyeksi_ids')->get(['id', 'proyeksi_ids'])
                ->filter(fn (RadiologyExam $e) => in_array($ref->id, $e->proyeksi_ids ?? [], true))->count(),
            JenisReferensi::Alat, JenisReferensi::Parameter => 0,
        };
    }

    /**
     * Padanan SQL RadiologyExamFhirMapper::missing() === [] (LOINC divalidasi saat simpan).
     *
     * @param  Builder<RadiologyExam>  $q
     * @return Builder<RadiologyExam>
     */
    private function siapSatuSehat(Builder $q): Builder
    {
        return $q->whereNotNull('loinc_code')
            ->whereHas('modalitas', fn (Builder $m) => $m->where('is_active', true)->whereNotNull('kode_standar'))
            ->where(fn (Builder $w) => $w->where('kontras', '<>', KebutuhanKontras::Dengan->value)->orWhereNotNull('bahan_kontras_id'));
    }

    /** @param list<string> $sqlFragments konstanta literal CARI_* (bukan input pengguna) */
    private function search(Builder $q, string $term, array $sqlFragments): void
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
        $q->where(function (Builder $w) use ($sqlFragments, $like) {
            foreach ($sqlFragments as $sql) {
                $w->orWhereRaw($sql, [$like]);
            }
        });
    }
}
