<?php

namespace App\Services\Farmasi;

use App\Enums\Farmasi\JenisReferensiFarmasi;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Models\PharmacyManufacturer;
use App\Models\PharmacyReference;
use App\Services\AuditLogService;
use App\Support\Fhir\MedicationFhirMapper;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Produk farmasi (obat, BMHP, alkes) di atas tabel drug_products, plus konversi kemasan dan kesiapan SATUSEHAT.
 * Produk tidak pernah dihapus, hanya diarsipkan (is_active = false).
 */
final class ProdukFarmasiService
{
    public function __construct(private readonly MasterFarmasiService $master) {}

    /** @param array{status?: ?string, kelas?: ?string} $filters */
    public function list(string $term, array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $p = DrugProduct::query()->with(['manufacturerRef:id,nama', 'packagings'])
            ->when($term !== '', fn (Builder $q) => $q->search($term))
            ->when($filters['kelas'] ?? null, fn (Builder $q, string $k) => $q->where('kelas', $k))
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->orderBy('name')->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $this->pasangKesiapan($p->getCollection()->all());

        return $p;
    }

    /** @return array{total:int, aktif:int, diarsipkan:int, siapSatuSehat:int} */
    public function ringkasan(): array
    {
        // Satu query (DB remote: tiap round-trip mahal). "Siap" = padanan SQL kasar dari
        // MedicationFhirMapper::missing() untuk kelas Obat: aktif + KFA 8 digit diawali 92/93.
        $r = DrugProduct::query()->toBase()->selectRaw(
            'COUNT(*) AS total, '
            .'SUM(CASE WHEN is_active = ? THEN 1 ELSE 0 END) AS aktif, '
            ."SUM(CASE WHEN is_active = ? AND kelas = 'Obat' AND (kfa_code LIKE '92______' OR kfa_code LIKE '93______') THEN 1 ELSE 0 END) AS siap",
            [true, true],
        )->first();

        $total = (int) $r->total;
        $aktif = (int) $r->aktif;

        return ['total' => $total, 'aktif' => $aktif, 'diarsipkan' => $total - $aktif, 'siapSatuSehat' => (int) $r->siap];
    }

    /** @param array<string, mixed> $attrs */
    public function simpan(?DrugProduct $produk, array $attrs, ?string $kodeLokal, ?int $produsenId, ?int $userId): DrugProduct
    {
        $baru = $produk === null;
        $mfr = $produsenId ? PharmacyManufacturer::find($produsenId) : null;
        if ($mfr && ! $mfr->is_active && $produk?->manufacturer_id !== $mfr->id) {
            throw ValidationException::withMessages(['produsenId' => 'Produsen nonaktif tidak dapat dipilih.']);
        }

        $attrs = [...$attrs, 'manufacturer_id' => $mfr?->id, 'manufacturer' => $mfr?->nama, 'updated_by' => $userId];

        if ($baru) {
            $produk = $kodeLokal !== null
                ? DrugProduct::create([...$attrs, 'kode_lokal' => $kodeLokal, 'is_active' => true, 'source' => 'Master Farmasi'])
                : $this->master->buatDenganKodeOtomatis(
                    fn (string $kode) => DrugProduct::create([...$attrs, 'kode_lokal' => $kode, 'is_active' => true, 'source' => 'Master Farmasi']),
                    fn () => $this->kodeLokalBerikutnya(),
                );
        } else {
            $produk->fill([...$attrs, ...($kodeLokal !== null ? ['kode_lokal' => $kodeLokal] : [])])->save();
        }

        AuditLogService::record($userId, $baru ? 'farmasi.produk.create' : 'farmasi.produk.update',
            $baru ? 'Produk farmasi ditambahkan' : 'Produk farmasi diubah', null,
            ['id' => $produk->id, 'kodeLokal' => $produk->kode_lokal, 'kfaCode' => $produk->kfa_code]);

        return $this->muat($produk);
    }

    public function status(DrugProduct $produk, bool $aktif, ?int $userId): DrugProduct
    {
        $produk->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
        AuditLogService::record($userId, 'farmasi.produk.status', $aktif ? 'Produk farmasi diaktifkan' : 'Produk farmasi diarsipkan',
            null, ['id' => $produk->id, 'aktif' => $aktif]);

        return $this->muat($produk);
    }

    /** @param array{satuan: string, kode: string, isi: int} $data */
    public function tambahKemasan(DrugProduct $produk, array $data, ?int $userId): DrugProduct
    {
        $dobel = $produk->packagings()->where('is_active', true)
            ->whereRaw('LOWER(satuan) = ?', [mb_strtolower($data['satuan'])])->exists();
        if ($dobel) {
            throw ValidationException::withMessages(['satuan' => 'Satuan kemasan ini sudah ada dan aktif.']);
        }
        if (mb_strtolower($data['satuan']) === mb_strtolower((string) $produk->satuan_dasar)) {
            throw ValidationException::withMessages(['satuan' => 'Satuan kemasan tidak boleh sama dengan satuan dasar.']);
        }

        $k = $produk->packagings()->create([...$data, 'is_active' => true]);
        AuditLogService::record($userId, 'farmasi.produk.kemasan', 'Konversi kemasan ditambahkan', null,
            ['produkId' => $produk->id, 'kemasanId' => $k->id, 'satuan' => $k->satuan, 'isi' => $k->isi]);

        return $this->muat($produk);
    }

    public function statusKemasan(DrugProduct $produk, DrugProductPackaging $kemasan, bool $aktif, ?int $userId): DrugProduct
    {
        abort_unless((int) $kemasan->drug_product_id === $produk->id, 404);
        if ($aktif && $produk->packagings()->where('is_active', true)->whereKeyNot($kemasan->id)
            ->whereRaw('LOWER(satuan) = ?', [mb_strtolower($kemasan->satuan)])->exists()) {
            throw ValidationException::withMessages(['satuan' => 'Sudah ada kemasan aktif dengan satuan yang sama.']);
        }
        $kemasan->update(['is_active' => $aktif]);
        AuditLogService::record($userId, 'farmasi.produk.kemasan', $aktif ? 'Konversi kemasan diaktifkan' : 'Konversi kemasan diarsipkan',
            null, ['produkId' => $produk->id, 'kemasanId' => $kemasan->id, 'aktif' => $aktif]);

        return $this->muat($produk);
    }

    /** @return array<string, mixed> kesiapan + pratinjau FHIR Medication */
    public function satusehat(DrugProduct $produk): array
    {
        $produk->loadMissing('manufacturerRef');
        [$bahan, $bentuk] = $this->petaReferensi();
        $m = $this->mapper($produk, $bahan, $bentuk);

        return [
            'status' => $m->status(),
            'berlaku' => $m->berlaku(),
            'kendala' => $m->missing(),
            'saran' => $m->warnings(),
            'resource' => $m->berlaku() ? $m->preview() : null,
        ];
    }

    private function muat(DrugProduct $produk): DrugProduct
    {
        $produk->load(['manufacturerRef:id,nama', 'packagings']);
        $this->pasangKesiapan([$produk]);

        return $produk;
    }

    /** @param list<DrugProduct> $produk */
    private function pasangKesiapan(array $produk): void
    {
        if ($produk === []) {
            return;
        }
        [$bahan, $bentuk] = $this->petaReferensi();
        foreach ($produk as $p) {
            $m = $this->mapper($p, $bahan, $bentuk);
            $p->setRelation('kesiapan', ['status' => $m->status(), 'kendala' => $m->missing(), 'saran' => $m->warnings()]);
        }
    }

    private function mapper(DrugProduct $p, array $bahan, array $bentuk): MedicationFhirMapper
    {
        return new MedicationFhirMapper($p, $bahan, $bentuk);
    }

    /**
     * Bahan aktif & bentuk sediaan aktif dalam satu query, sebagai peta nama huruf kecil => referensi.
     *
     * @return array{0: array<string, array{kode: string, nama: string}>, 1: array<string, array{kode: string, nama: string}>}
     */
    private function petaReferensi(): array
    {
        $peta = [JenisReferensiFarmasi::BahanAktif->value => [], JenisReferensiFarmasi::BentukSediaan->value => []];
        PharmacyReference::query()->where('is_active', true)
            ->whereIn('jenis', array_keys($peta))
            ->get(['jenis', 'kode', 'nama'])
            ->each(function (PharmacyReference $r) use (&$peta) {
                $peta[$r->jenis->value][mb_strtolower($r->nama)] = ['kode' => $r->kode, 'nama' => $r->nama];
            });

        return [$peta[JenisReferensiFarmasi::BahanAktif->value], $peta[JenisReferensiFarmasi::BentukSediaan->value]];
    }

    private function kodeLokalBerikutnya(): string
    {
        $maks = DrugProduct::query()->where('kode_lokal', 'like', 'OBT-%')->pluck('kode_lokal')
            ->map(fn (string $k) => ctype_digit(substr($k, 4)) ? (int) substr($k, 4) : 0)->max() ?? 0;

        return 'OBT-'.str_pad((string) ($maks + 1), 4, '0', STR_PAD_LEFT);
    }
}
