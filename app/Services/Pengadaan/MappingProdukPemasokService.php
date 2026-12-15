<?php

namespace App\Services\Pengadaan;

use App\Models\DrugProduct;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Mapping Produk Pemasok: produk Master Farmasi (drug_products) x pemasok, harga beli per satuan.
 * - Satuan harus satuan dasar produk atau satuan kemasan aktifnya (bila produk punya data satuan).
 * - Satu produk boleh dipasok banyak pemasok; pasangan (pemasok, produk, satuan) unik.
 * - Mapping aktif butuh pemasok aktif dan produk aktif.
 * - Boleh dihapus selama belum dirujuk dokumen pengadaan (belum ada modul PO).
 */
final class MappingProdukPemasokService
{
    private const URUT = [
        'produkNama' => 'drug_products.name', 'pemasokNama' => 'suppliers.nama', 'hargaBeli' => 'supplier_products.harga_beli',
        'moq' => 'supplier_products.moq', 'status' => 'supplier_products.is_active',
    ];

    /** @param  array{search: ?string, status: ?string, pemasokId: ?int, sort: ?string, dir: string}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        $kolom = self::URUT[$f['sort'] ?? 'produkNama'] ?? 'drug_products.name';
        $arah = $kolom === 'supplier_products.is_active' ? ($f['dir'] === 'asc' ? 'desc' : 'asc') : $f['dir'];

        return $this->query($f)->orderBy($kolom, $arah)->orderBy('supplier_products.id')
            ->paginate($perPage, ['supplier_products.*'], 'page', $page);
    }

    /** @return array{total: int, aktif: int, nonaktif: int} */
    public function ringkasan(): array
    {
        $total = SupplierProduct::query()->count();
        $aktif = SupplierProduct::query()->where('is_active', true)->count();

        return ['total' => $total, 'aktif' => $aktif, 'nonaktif' => $total - $aktif];
    }

    /** Pilihan produk untuk form mapping: produk aktif + daftar satuannya (maks 20). */
    public function produkOpsi(?string $search): array
    {
        return DrugProduct::query()->with(['packagings' => fn ($q) => $q->where('is_active', true)])
            ->where('is_active', true)
            ->when($search, fn ($q, $s) => $q->search($s))
            ->orderBy('name')->limit(20)->get()
            ->map(fn (DrugProduct $p) => [
                'id' => (string) $p->id, 'kode' => $p->kode_lokal, 'nama' => $p->name, 'kelas' => $p->kelas ?? 'Obat',
                'satuan' => $this->satuanProduk($p),
            ])->values()->all();
    }

    /** @param  array<string, mixed>  $data */
    public function create(array $data, ?int $userId): SupplierProduct
    {
        $data['is_active'] ??= true;
        $data['satuan'] = $this->periksa($data, null);

        try {
            $m = SupplierProduct::create([...$data, 'created_by' => $userId, 'updated_by' => $userId]);
        } catch (UniqueConstraintViolationException) {
            throw $this->galatDuplikat();
        }
        $m->load(['supplier', 'product']);
        AuditLogService::record($userId, 'supplier_product.create', "Mapping {$m->product->name} - {$m->supplier->nama} ditambahkan.", null, ['id' => $m->id]);

        return $m;
    }

    /** @param  array<string, mixed>  $data */
    public function update(SupplierProduct $m, array $data, ?int $userId): SupplierProduct
    {
        $data['is_active'] ??= $m->is_active;
        $data['satuan'] = $this->periksa($data, $m);
        $m->fill($data);
        $berubah = array_keys($m->getDirty());

        if ($berubah !== []) {
            try {
                $m->updated_by = $userId;
                $m->save();
            } catch (UniqueConstraintViolationException) {
                throw $this->galatDuplikat();
            }
            $m->load(['supplier', 'product']);
            AuditLogService::record($userId, 'supplier_product.update', "Mapping {$m->product->name} - {$m->supplier->nama} diubah.", null, ['id' => $m->id, 'kolom' => $berubah]);
        }

        return $m->load(['supplier', 'product']);
    }

    public function delete(SupplierProduct $m, ?int $userId): void
    {
        $m->load(['supplier', 'product']);
        $m->delete();
        AuditLogService::record($userId, 'supplier_product.delete', "Mapping {$m->product->name} - {$m->supplier->nama} dihapus.", null, [
            'id' => $m->id, 'supplier_id' => $m->supplier_id, 'drug_product_id' => $m->drug_product_id, 'satuan' => $m->satuan, 'harga_beli' => $m->harga_beli,
        ]);
    }

    /** @param  array{search: ?string, status: ?string, pemasokId: ?int, sort: ?string, dir: string}  $f */
    public function ekspor(array $f): StreamedResponse
    {
        $rows = $this->query($f)->orderBy('drug_products.name')->orderBy('supplier_products.id')->limit(10000)->get(['supplier_products.*']);
        $rows->load(['supplier:id,kode,nama', 'product:id,kode_lokal,name']);
        $aman = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($rows, $aman) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['No', 'Produk', 'Kode Produk', 'Kode Pemasok', 'Pemasok', 'Harga Beli', 'Satuan', 'MOQ', 'Lead Time (hari)', 'Status']);
            foreach ($rows as $i => $m) {
                fputcsv($out, array_map($aman, [
                    $i + 1, $m->product->name, $m->product->kode_lokal, $m->supplier->kode, $m->supplier->nama, $m->harga_beli, $m->satuan,
                    $m->moq, $m->lead_time_hari ?? '', $m->is_active ? 'Aktif' : 'Nonaktif',
                ]));
            }
            fclose($out);
        }, 'mapping-produk-pemasok-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return list<string> satuan dasar + satuan kemasan aktif (tanpa duplikat) */
    public function satuanProduk(DrugProduct $p): array
    {
        $kemasan = $p->relationLoaded('packagings') ? $p->packagings : $p->packagings()->where('is_active', true)->get();

        return collect([$p->satuan_dasar])->merge($kemasan->where('is_active', true)->pluck('satuan'))
            ->filter()->map(fn ($s) => trim((string) $s))->unique(fn ($s) => mb_strtolower($s))->values()->all();
    }

    // ---------------------------------------------------------------------------------------------

    /** @param  array{search: ?string, status: ?string, pemasokId: ?int, sort: ?string, dir: string}  $f */
    private function query(array $f): Builder
    {
        return SupplierProduct::query()
            ->join('drug_products', 'drug_products.id', '=', 'supplier_products.drug_product_id')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_products.supplier_id')
            ->with(['supplier:id,kode,nama,is_active', 'product:id,kode_lokal,name,is_active'])
            ->when($f['pemasokId'], fn ($q, $id) => $q->where('supplier_products.supplier_id', $id))
            ->when($f['status'], fn ($q, $s) => $q->where('supplier_products.is_active', $s === 'aktif'))
            ->when($f['search'], function ($q, $s) {
                $like = '%'.addcslashes(mb_strtolower($s), '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(drug_products.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(drug_products.kode_lokal) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(suppliers.nama) LIKE ?', [$like]));
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return string satuan dengan penulisan baku dari master produk
     */
    private function periksa(array $data, ?SupplierProduct $lama): string
    {
        $pemasok = Supplier::query()->findOrFail($data['supplier_id']);
        $produk = DrugProduct::query()->findOrFail($data['drug_product_id']);
        $gantiPemasok = ! $lama || $lama->supplier_id !== $pemasok->id;
        $gantiProduk = ! $lama || $lama->drug_product_id !== $produk->id;

        if (! $pemasok->is_active && ($gantiPemasok || $data['is_active'])) {
            throw ValidationException::withMessages(['pemasokId' => "Pemasok {$pemasok->nama} sedang diarsipkan. Aktifkan pemasok terlebih dahulu."]);
        }
        if (! $produk->is_active && ($gantiProduk || $data['is_active'])) {
            throw ValidationException::withMessages(['produkId' => "Produk {$produk->name} nonaktif di Master Produk."]);
        }

        $satuan = $this->satuanProduk($produk);
        $cocok = collect($satuan)->first(fn ($s) => mb_strtolower($s) === mb_strtolower($data['satuan']));
        if ($satuan !== [] && $cocok === null && ($gantiProduk || $lama->satuan !== $data['satuan'])) {
            throw ValidationException::withMessages(['satuan' => 'Satuan harus salah satu dari: '.implode(', ', $satuan).'.']);
        }

        $duplikat = SupplierProduct::query()->where('supplier_id', $pemasok->id)->where('drug_product_id', $produk->id)
            ->whereRaw('LOWER(satuan) = ?', [mb_strtolower($data['satuan'])])
            ->when($lama, fn ($q) => $q->whereKeyNot($lama->id))->exists();
        if ($duplikat) {
            throw $this->galatDuplikat();
        }

        return $cocok ?? $data['satuan'];
    }

    private function galatDuplikat(): ValidationException
    {
        return ValidationException::withMessages(['produkId' => 'Produk ini sudah dipetakan ke pemasok tersebut dengan satuan yang sama.']);
    }
}
