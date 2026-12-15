<?php

namespace App\Services\Pengadaan;

use App\Enums\Pengadaan\JenisPemasok;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Master Pemasok. Kode `SUP-000001` dibuat otomatis bila kosong. Tidak ada hapus: arsip = nonaktif.
 * Mengarsipkan pemasok ikut menonaktifkan mapping produknya yang aktif (diaktifkan ulang manual).
 */
final class PemasokService
{
    private const URUT = ['kode' => 'kode', 'nama' => 'nama', 'jenis' => 'jenis', 'tempoHari' => 'tempo_hari', 'status' => 'is_active'];

    /** @param  array{search: ?string, status: ?string, sort: ?string, dir: string}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        $kolom = self::URUT[$f['sort'] ?? 'kode'] ?? 'kode';
        // Status: "aktif" dulu saat menaik (is_active desc).
        $arah = $kolom === 'is_active' ? ($f['dir'] === 'asc' ? 'desc' : 'asc') : $f['dir'];

        return Supplier::query()
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->when($f['status'], fn ($q, $s) => $q->where('is_active', $s === 'aktif'))
            ->withCount(['products as jumlah_mapping_aktif' => fn ($q) => $q->where('is_active', true)])
            ->orderBy($kolom, $arah)->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array{total: int, aktif: int, nonaktif: int} */
    public function ringkasan(): array
    {
        $total = Supplier::query()->count();
        $aktif = Supplier::query()->where('is_active', true)->count();

        return ['total' => $total, 'aktif' => $aktif, 'nonaktif' => $total - $aktif];
    }

    /** Semua pemasok (filter & pilihan mapping) + jenis. */
    public function opsi(): array
    {
        return [
            'pemasok' => Supplier::query()->orderBy('nama')->limit(1000)->get(['id', 'kode', 'nama', 'is_active'])
                ->map(fn (Supplier $s) => ['id' => (string) $s->id, 'kode' => $s->kode, 'nama' => $s->nama, 'status' => $s->is_active ? 'aktif' : 'nonaktif'])->values(),
            'jenis' => collect(JenisPemasok::cases())->map(fn (JenisPemasok $j) => ['value' => $j->value, 'label' => $j->label()])->values(),
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function create(array $data, ?int $userId): Supplier
    {
        $data['is_active'] ??= true;
        $otomatis = ! isset($data['kode']);

        for ($coba = 0; ; $coba++) {
            try {
                $s = Supplier::create([...$data, 'kode' => $data['kode'] ?? $this->kodeBerikutnya(), 'created_by' => $userId, 'updated_by' => $userId]);
                break;
            } catch (UniqueConstraintViolationException $e) {
                // Dua pengguna menyimpan bersamaan dengan kode otomatis yang sama: ambil nomor berikutnya.
                if (! $otomatis || $coba >= 3) {
                    throw ValidationException::withMessages(['kode' => 'Kode pemasok sudah digunakan.']);
                }
            }
        }

        AuditLogService::record($userId, 'supplier.create', "Pemasok {$s->nama} ({$s->kode}) ditambahkan.", null, ['id' => $s->id]);

        return $s;
    }

    /** @param  array<string, mixed>  $data */
    public function update(Supplier $s, array $data, ?int $userId): Supplier
    {
        $nonaktifkan = array_key_exists('is_active', $data) && $data['is_active'] === false && $s->is_active;
        $s->fill($data);
        $berubah = array_keys($s->getDirty());
        if ($berubah === []) {
            return $s;
        }

        DB::transaction(function () use ($s, $userId, $nonaktifkan) {
            $s->updated_by = $userId;
            $s->save();
            if ($nonaktifkan) {
                $this->nonaktifkanMapping($s, $userId);
            }
        });
        AuditLogService::record($userId, 'supplier.update', "Pemasok {$s->nama} ({$s->kode}) diubah.", null, ['id' => $s->id, 'kolom' => $berubah]);

        return $s;
    }

    /** @return array{0: Supplier, 1: int} pemasok + jumlah mapping yang ikut dinonaktifkan */
    public function setStatus(Supplier $s, bool $aktif, ?int $userId): array
    {
        if ($s->is_active === $aktif) {
            return [$s, 0];
        }

        $jumlah = DB::transaction(function () use ($s, $aktif, $userId) {
            $s->update(['is_active' => $aktif, 'updated_by' => $userId]);

            return $aktif ? 0 : $this->nonaktifkanMapping($s, $userId);
        });
        AuditLogService::record($userId, $aktif ? 'supplier.activate' : 'supplier.deactivate',
            "Pemasok {$s->nama} ({$s->kode}) ".($aktif ? 'diaktifkan.' : "diarsipkan; {$jumlah} mapping dinonaktifkan."), null, ['id' => $s->id]);

        return [$s, $jumlah];
    }

    private function nonaktifkanMapping(Supplier $s, ?int $userId): int
    {
        return SupplierProduct::query()->where('supplier_id', $s->id)->where('is_active', true)
            ->update(['is_active' => false, 'updated_by' => $userId, 'updated_at' => now()]);
    }

    private function kodeBerikutnya(): string
    {
        $n = (int) Supplier::query()->max('id') + 1;
        do {
            $kode = 'SUP-'.str_pad((string) $n++, 6, '0', STR_PAD_LEFT);
        } while (Supplier::query()->where('kode', $kode)->exists());

        return $kode;
    }
}
