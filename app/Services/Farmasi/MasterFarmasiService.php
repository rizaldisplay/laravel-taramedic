<?php

namespace App\Services\Farmasi;

use App\Enums\Farmasi\JenisReferensiFarmasi;
use App\Models\DrugProduct;
use App\Models\PharmacyManufacturer;
use App\Models\PharmacyReference;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Referensi farmasi (termasuk formularium, obat khusus, template racikan) dan produsen. */
final class MasterFarmasiService
{
    private const CARI_REFERENSI = ['LOWER(nama) LIKE ?', 'LOWER(kode) LIKE ?', 'LOWER(keterangan) LIKE ?'];

    private const CARI_PRODUSEN = ['LOWER(nama) LIKE ?', 'LOWER(kode) LIKE ?', 'LOWER(pemasok_nama) LIKE ?', 'LOWER(pemasok_kode) LIKE ?'];

    /** Jenis yang dipakai produk lewat teks nama => kolom drug_products. */
    private const DIPAKAI_PRODUK = [
        'bentuk_sediaan' => 'dosage_form',
        'golongan_obat' => 'golongan',
        'kategori_produk' => 'kategori',
        'satuan' => 'satuan_dasar',
    ];

    /** @param array{status?: ?string} $filters */
    public function listReferensi(JenisReferensiFarmasi $jenis, string $term, array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        return PharmacyReference::query()->ofJenis($jenis)->with('updater')
            ->when($term !== '', fn (Builder $q) => self::search($q, $term, self::CARI_REFERENSI))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->orderBy('kode')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** Jumlah per jenis referensi (badge kartu kategori). @return array<string, array{total:int, aktif:int}> */
    public function ringkasanReferensi(): array
    {
        $rows = PharmacyReference::query()->selectRaw('jenis, is_active, COUNT(*) as n')->groupBy('jenis', 'is_active')->get();

        return collect(JenisReferensiFarmasi::cases())->mapWithKeys(function (JenisReferensiFarmasi $j) use ($rows) {
            $hitung = fn (bool $aktif) => (int) $rows->first(
                fn ($r) => $r->getRawOriginal('jenis') === $j->value && (bool) $r->is_active === $aktif
            )?->n;

            return [$j->value => ['total' => $hitung(true) + $hitung(false), 'aktif' => $hitung(true)]];
        })->all();
    }

    /** @param array<string, mixed> $attrs */
    public function simpanReferensi(?PharmacyReference $ref, JenisReferensiFarmasi $jenis, array $attrs, ?int $userId): PharmacyReference
    {
        $baru = $ref === null;
        $ref ??= new PharmacyReference(['jenis' => $jenis, 'created_by' => $userId, 'is_active' => true]);
        $ref->fill([...$attrs, 'updated_by' => $userId])->save();

        AuditLogService::record($userId, $baru ? 'farmasi.referensi.create' : 'farmasi.referensi.update',
            ($baru ? 'Referensi farmasi ditambahkan: ' : 'Referensi farmasi diubah: ').$jenis->label(), null,
            ['id' => $ref->id, 'jenis' => $jenis->value, 'kode' => $ref->kode]);

        return $ref->load('updater');
    }

    public function statusReferensi(PharmacyReference $ref, bool $aktif, ?int $userId): PharmacyReference
    {
        $ref->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
        AuditLogService::record($userId, 'farmasi.referensi.status', 'Status referensi farmasi diubah', null,
            ['id' => $ref->id, 'jenis' => $ref->jenis->value, 'aktif' => $aktif]);

        return $ref->load('updater');
    }

    /** Hapus permanen hanya bila tidak dipakai produk (dicocokkan per nama); selain itu sarankan nonaktif. */
    public function hapusReferensi(PharmacyReference $ref, ?int $userId): void
    {
        $dipakai = $this->dipakaiProduk($ref);
        if ($dipakai > 0) {
            throw ValidationException::withMessages([
                'referensi' => "Masih dipakai {$dipakai} produk. Nonaktifkan saja agar riwayat produk tetap utuh.",
            ]);
        }

        $payload = ['id' => $ref->id, 'jenis' => $ref->jenis->value, 'kode' => $ref->kode, 'nama' => $ref->nama];
        $ref->delete();
        AuditLogService::record($userId, 'farmasi.referensi.delete', 'Referensi farmasi dihapus', null, $payload);
    }

    /** @param array{status?: ?string} $filters */
    public function listProdusen(string $term, array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        return PharmacyManufacturer::query()
            ->when($term !== '', fn (Builder $q) => self::search($q, $term, self::CARI_PRODUSEN))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->orderBy('nama')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @param array<string, mixed> $attrs */
    public function simpanProdusen(?PharmacyManufacturer $mfr, array $attrs, ?bool $aktif, ?int $userId): PharmacyManufacturer
    {
        $baru = $mfr === null;

        $mfr = DB::transaction(function () use ($mfr, $attrs, $aktif, $userId) {
            if ($mfr === null) {
                return $this->buatDenganKodeOtomatis(fn (string $kode) => PharmacyManufacturer::create([
                    ...$attrs, 'kode' => $kode, 'is_active' => true, 'created_by' => $userId, 'updated_by' => $userId,
                ]), fn () => $this->kodeProdusenBerikutnya());
            }
            $mfr->fill([...$attrs, 'updated_by' => $userId]);
            if ($aktif !== null) {
                $mfr->is_active = $aktif;
            }
            $mfr->save();
            // Salinan teks untuk endpoint lama /farmasi/produk-obat.
            $mfr->products()->update(['manufacturer' => $mfr->nama]);

            return $mfr;
        });

        AuditLogService::record($userId, $baru ? 'farmasi.produsen.create' : 'farmasi.produsen.update',
            $baru ? 'Produsen ditambahkan' : 'Produsen diubah', null, ['id' => $mfr->id, 'kode' => $mfr->kode]);

        return $mfr;
    }

    public function statusProdusen(PharmacyManufacturer $mfr, bool $aktif, ?int $userId): PharmacyManufacturer
    {
        $mfr->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
        AuditLogService::record($userId, 'farmasi.produsen.status', 'Status produsen diubah', null, ['id' => $mfr->id, 'aktif' => $aktif]);

        return $mfr;
    }

    /**
     * Opsi form (hanya data aktif). Bahan aktif tidak disertakan karena katalog KFA besar.
     *
     * @return array<string, mixed>
     */
    public function opsi(): array
    {
        $refs = PharmacyReference::query()->where('is_active', true)
            ->whereIn('jenis', [
                JenisReferensiFarmasi::BentukSediaan->value, JenisReferensiFarmasi::Satuan->value,
                JenisReferensiFarmasi::GolonganObat->value, JenisReferensiFarmasi::KategoriProduk->value,
                JenisReferensiFarmasi::RutePemberian->value,
            ])
            ->orderBy('nama')->get(['id', 'jenis', 'kode', 'nama'])
            ->groupBy(fn (PharmacyReference $r) => $r->jenis->value);

        $map = fn (JenisReferensiFarmasi $j) => ($refs[$j->value] ?? collect())
            ->map(fn (PharmacyReference $r) => ['id' => $r->id, 'kode' => $r->kode, 'nama' => $r->nama])->values();

        return [
            'bentukSediaan' => $map(JenisReferensiFarmasi::BentukSediaan),
            'satuan' => $map(JenisReferensiFarmasi::Satuan),
            'golonganObat' => $map(JenisReferensiFarmasi::GolonganObat),
            'kategoriProduk' => $map(JenisReferensiFarmasi::KategoriProduk),
            'rutePemberian' => $map(JenisReferensiFarmasi::RutePemberian),
            'produsen' => PharmacyManufacturer::query()->where('is_active', true)->orderBy('nama')
                ->get(['id', 'kode', 'nama'])->map(fn (PharmacyManufacturer $m) => ['id' => $m->id, 'kode' => $m->kode, 'nama' => $m->nama])->values(),
        ];
    }

    /**
     * Produk aktif + satuan dasar + kemasan aktif untuk form tarif (maks. 1000, urut nama).
     * Dipisah dari opsi() agar halaman lain tidak ikut memuat daftar produk.
     *
     * @return list<array<string, mixed>>
     */
    public function opsiProduk(): array
    {
        return DrugProduct::query()->where('is_active', true)
            ->with(['packagings' => fn ($q) => $q->where('is_active', true)->select(['id', 'drug_product_id', 'satuan'])])
            ->orderBy('name')->limit(1000)->get(['id', 'kode_lokal', 'name', 'satuan_dasar'])
            ->map(fn (DrugProduct $p) => [
                'id' => $p->id,
                'kode' => $p->kode_lokal,
                'nama' => $p->name,
                'satuanDasar' => $p->satuan_dasar,
                'kemasan' => $p->packagings->pluck('satuan')->values(),
            ])->values()->all();
    }

    /** @return array{total:int, aktif:int} */
    public function ringkasanProdusen(): array
    {
        $r = PharmacyManufacturer::query()->toBase()
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN is_active = ? THEN 1 ELSE 0 END) AS aktif', [true])->first();

        return ['total' => (int) $r->total, 'aktif' => (int) $r->aktif];
    }

    private function dipakaiProduk(PharmacyReference $ref): int
    {
        $kolom = self::DIPAKAI_PRODUK[$ref->jenis->value] ?? null;
        if ($kolom !== null) {
            return DrugProduct::query()->whereRaw("LOWER({$kolom}) = ?", [mb_strtolower($ref->nama)])->count();
        }
        if ($ref->jenis === JenisReferensiFarmasi::BahanAktif) {
            $like = '%'.addcslashes(mb_strtolower($ref->nama), '%_\\').'%';

            return DrugProduct::query()->whereRaw('LOWER(active_ingredient) LIKE ?', [$like])->count();
        }

        return 0;
    }

    private function kodeProdusenBerikutnya(): string
    {
        $terakhir = PharmacyManufacturer::query()->where('kode', 'like', 'MFR-%')->orderByDesc('kode')->value('kode');
        $n = $terakhir ? ((int) substr($terakhir, 4)) + 1 : 1;

        return 'MFR-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Membuat baris dengan kode berurutan; bila bentrok (permintaan serentak) coba ulang dengan kode berikutnya.
     *
     * @template T
     *
     * @param  callable(string): T  $buat
     * @param  callable(): string  $kodeBerikutnya
     * @return T
     */
    public function buatDenganKodeOtomatis(callable $buat, callable $kodeBerikutnya): mixed
    {
        for ($coba = 0; ; $coba++) {
            try {
                return DB::transaction(fn () => $buat($kodeBerikutnya()));
            } catch (UniqueConstraintViolationException $e) {
                if ($coba >= 2) {
                    throw $e;
                }
            }
        }
    }

    /** @param list<string> $sqlFragments konstanta literal (bukan input pengguna) */
    public static function search(Builder $q, string $term, array $sqlFragments): void
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
        $q->where(function (Builder $w) use ($sqlFragments, $like) {
            foreach ($sqlFragments as $sql) {
                $w->orWhereRaw($sql, [$like]);
            }
        });
    }
}
