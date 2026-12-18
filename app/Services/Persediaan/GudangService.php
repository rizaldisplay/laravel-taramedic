<?php

namespace App\Services\Persediaan;

use App\Enums\Pengadaan\StatusPenerimaan;
use App\Models\GoodsReceipt;
use App\Models\StockLedger;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Master Gudang. Dokumen & stock_ledger merujuk gudang lewat NAMA (kolom string `gudang`), jadi:
 * - ganti nama = perbarui kolom `gudang` di semua kolom Warehouse::KOLOM_GUDANG dalam satu transaksi;
 * - arsip ditolak bila masih ada saldo stok atau penerimaan draft ke gudang itu;
 * - hapus permanen hanya bila nama gudang belum pernah dipakai dokumen mana pun.
 */
final class GudangService
{
    /** @param  array{search: ?string, status: ?string}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return Warehouse::query()
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->when($f['status'], fn ($q, $s) => $q->where('is_active', $s === 'aktif'))
            ->orderByDesc('is_active')->orderBy('nama')->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array{total: int, aktif: int, nonaktif: int} */
    public function ringkasan(): array
    {
        $total = Warehouse::query()->count();
        $aktif = Warehouse::query()->where('is_active', true)->count();

        return ['total' => $total, 'aktif' => $aktif, 'nonaktif' => $total - $aktif];
    }

    /**
     * Nama gudang (huruf kecil) di antara $nama yang sudah dipakai dokumen/ledger. Satu kueri per tabel.
     *
     * @param  list<string>  $nama
     * @return array<string, true>
     */
    public function namaDipakai(array $nama): array
    {
        if ($nama === []) {
            return [];
        }
        $kecil = array_values(array_unique(array_map(fn ($n) => mb_strtolower($n), $nama)));
        $dipakai = [];
        foreach (Warehouse::KOLOM_GUDANG as $tabel => $kolom) {
            foreach ($kolom as $k) {
                foreach (DB::table($tabel)->whereIn(DB::raw("LOWER({$k})"), $kecil)->distinct()->pluck($k) as $g) {
                    $dipakai[mb_strtolower((string) $g)] = true;
                }
            }
        }

        return $dipakai;
    }

    /** @param  array<string, mixed>  $data */
    public function create(array $data, ?int $userId): Warehouse
    {
        $this->periksaUnik($data, null);
        $g = Warehouse::create([...$data, 'is_active' => true, 'created_by' => $userId, 'updated_by' => $userId]);
        AuditLogService::record($userId, 'warehouse.create', "Gudang {$g->nama} ({$g->kode}) ditambahkan.", null, ['id' => $g->id]);

        return $g;
    }

    /** @param  array<string, mixed>  $data */
    public function update(Warehouse $g, array $data, ?int $userId): Warehouse
    {
        $this->periksaUnik($data, $g->id);

        $diganti = DB::transaction(function () use ($g, $data, $userId) {
            $g = Warehouse::query()->lockForUpdate()->findOrFail($g->id);
            $namaLama = $g->nama;
            $g->fill($data);
            $berubah = array_keys($g->getDirty());
            if ($berubah === []) {
                return [$g, [], 0];
            }
            $g->updated_by = $userId;
            $g->save();

            // Nama = kunci rujukan dokumen & ledger: ikut diganti agar saldo per gudang tidak terpecah.
            $baris = 0;
            if (in_array('nama', $berubah, true)) {
                foreach (Warehouse::KOLOM_GUDANG as $tabel => $kolom) {
                    foreach ($kolom as $k) {
                        $baris += DB::table($tabel)->where($k, $namaLama)->update([$k => $g->nama]);
                    }
                }
            }

            return [$g, $berubah, $baris];
        });
        [$g, $berubah, $baris] = $diganti;

        if ($berubah !== []) {
            AuditLogService::record($userId, 'warehouse.update', "Gudang {$g->nama} ({$g->kode}) diubah.".($baris > 0 ? " Nama gudang diperbarui di {$baris} baris dokumen/ledger." : ''),
                null, ['id' => $g->id, 'kolom' => $berubah, 'barisDokumen' => $baris]);
        }

        return $g;
    }

    public function setStatus(Warehouse $g, bool $aktif, ?int $userId): Warehouse
    {
        if ($g->is_active === $aktif) {
            return $g;
        }
        if (! $aktif) {
            if ($this->adaSaldo($g->nama)) {
                throw ValidationException::withMessages(['status' => "Gudang {$g->nama} masih memiliki saldo stok. Pindahkan atau habiskan stoknya sebelum diarsipkan."]);
            }
            if (GoodsReceipt::query()->where('gudang', $g->nama)->where('status', StatusPenerimaan::Draft)->exists()) {
                throw ValidationException::withMessages(['status' => "Masih ada penerimaan barang draft ke gudang {$g->nama}. Posting atau batalkan dulu."]);
            }
        }

        $g->update(['is_active' => $aktif, 'updated_by' => $userId]);
        AuditLogService::record($userId, $aktif ? 'warehouse.activate' : 'warehouse.deactivate',
            "Gudang {$g->nama} ({$g->kode}) ".($aktif ? 'diaktifkan.' : 'diarsipkan.'), null, ['id' => $g->id]);

        return $g;
    }

    public function delete(Warehouse $g, ?int $userId): void
    {
        DB::transaction(function () use ($g) {
            $g = Warehouse::query()->lockForUpdate()->findOrFail($g->id);
            if ($this->namaDipakai([$g->nama]) !== []) {
                throw ValidationException::withMessages(['gudang' => "Gudang {$g->nama} sudah dipakai dokumen atau buku stok sehingga tidak bisa dihapus. Arsipkan saja."]);
            }
            $g->delete();
        });
        AuditLogService::record($userId, 'warehouse.delete', "Gudang {$g->nama} ({$g->kode}) dihapus permanen.", null, ['id' => $g->id, 'kode' => $g->kode]);
    }

    /** Ada batch dengan saldo > 0 di gudang ini. */
    private function adaSaldo(string $nama): bool
    {
        return StockLedger::query()->where('gudang', $nama)
            ->groupBy('drug_product_id', 'satuan', 'nomor_batch')
            ->havingRaw('SUM(jumlah) > 0')
            ->select('drug_product_id')->get()->isNotEmpty();
    }

    /** Kode & nama unik tanpa peka huruf (PostgreSQL membedakan huruf pada indeks unik). */
    private function periksaUnik(array $data, ?int $kecuali): void
    {
        $galat = [];
        foreach (['kode' => 'Kode gudang', 'nama' => 'Nama gudang'] as $kolom => $label) {
            $ada = Warehouse::query()->whereRaw("LOWER({$kolom}) = ?", [mb_strtolower($data[$kolom])])
                ->when($kecuali, fn ($q) => $q->whereKeyNot($kecuali))->exists();
            if ($ada) {
                $galat[$kolom] = "{$label} sudah digunakan.";
            }
        }
        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }
    }
}
