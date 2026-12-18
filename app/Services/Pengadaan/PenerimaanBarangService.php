<?php

namespace App\Services\Pengadaan;

use App\Enums\Pengadaan\AksiPesanan;
use App\Enums\Pengadaan\StatusPenerimaan;
use App\Enums\Pengadaan\StatusPesanan;
use App\Models\DrugProduct;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\ProcurementRequest;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Sequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Penerimaan Barang (GR). Alur status:
 *   draft --posting--> diposting   (stok bertambah di stock_ledger; PO: jumlah_diterima naik,
 *                                   status menjadi diterima_sebagian / diterima_penuh)
 *   draft --batalkan (wajib alasan)--> dibatalkan
 * Dokumen yang sudah diposting tidak bisa diubah atau dibatalkan (koreksi lewat modul persediaan / retur).
 * Dengan PO: hanya PO disetujui / diterima sebagian; produk, satuan, dan harga diambil dari item PO, dan
 * total per item PO tidak boleh melebihi sisa pesanan. Sisa dihitung ulang saat posting di dalam kunci baris,
 * karena beberapa draft untuk PO yang sama bisa ada bersamaan.
 */
final class PenerimaanBarangService
{
    public const MAKS_ITEM = 100;

    public function __construct(private readonly MappingProdukPemasokService $mapping) {}

    /** @param  array{search: ?string, sumber: ?string, status: ?string, poId: ?int, nomor: ?string}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return GoodsReceipt::query()
            ->with(['items.product:id,kode_lokal,name', 'pesanan:id,nomor', 'supplier:id,kode,nama', 'pembuat:id,name', 'pemosting:id,name'])
            ->when($f['nomor'], fn ($q, $n) => $q->where('nomor', $n))
            ->when($f['sumber'] === 'po', fn ($q) => $q->whereNotNull('purchase_order_id'))
            ->when($f['sumber'] === 'tanpa_po', fn ($q) => $q->whereNull('purchase_order_id'))
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($f['poId'], fn ($q, $id) => $q->where('purchase_order_id', $id))
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array{semua: int, po: int, tanpa_po: int, draft: int, diposting: int, dibatalkan: int} */
    public function ringkasan(): array
    {
        $per = GoodsReceipt::query()->selectRaw('status, COUNT(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');
        $po = GoodsReceipt::query()->whereNotNull('purchase_order_id')->count();
        $semua = (int) $per->sum();
        $hasil = ['semua' => $semua, 'po' => $po, 'tanpa_po' => $semua - $po];
        foreach (StatusPenerimaan::cases() as $s) {
            $hasil[$s->value] = (int) ($per[$s->value] ?? 0);
        }

        return $hasil;
    }

    /** @return array{pemasok: list<array<string, mixed>>, gudang: list<string>, poSiap: list<array<string, mixed>>} */
    public function opsi(): array
    {
        $gudang = GoodsReceipt::query()->select('gudang')->distinct()->pluck('gudang')
            ->merge(PurchaseOrder::query()->select('gudang')->distinct()->pluck('gudang'))
            ->merge(ProcurementRequest::query()->select('gudang')->distinct()->pluck('gudang'))
            ->unique()->sort()->values()->take(30)->all();

        return [
            'pemasok' => Supplier::query()->where('is_active', true)->orderBy('nama')->get(['id', 'kode', 'nama'])
                ->map(fn ($s) => ['id' => (string) $s->id, 'kode' => $s->kode, 'nama' => $s->nama])->all(),
            'gudang' => $gudang,
            'poSiap' => $this->poSiap(),
        ];
    }

    /** @return list<array{id: string, kode: string, nama: string, kelas: string, satuan: list<string>}> */
    public function produk(?string $search): array
    {
        return $this->mapping->produkOpsi($search);
    }

    /** @param  array<string, mixed>  $data  kolom header + items (lihat PenerimaanRequest::kolom) */
    public function create(array $data, User $user, bool $posting): GoodsReceipt
    {
        $gr = DB::transaction(function () use ($data, $user) {
            [$header, $items] = $this->siapkan($data);
            $tanggal = now()->format('Ymd');

            $gr = GoodsReceipt::create([
                ...$header,
                'nomor' => sprintf('GR-%s-%04d', $tanggal, Sequence::next('penerimaan_barang:'.$tanggal)),
                'status' => StatusPenerimaan::Draft,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $gr->items()->createMany($items);
            AuditLogService::record($user->id, 'goods_receipt.create', "Penerimaan barang {$gr->nomor} dibuat.", null, [
                'id' => $gr->id, 'purchase_order_id' => $gr->purchase_order_id,
            ]);

            return $gr;
        });

        return $posting ? $this->posting($gr, $user) : $gr;
    }

    /** @param  array<string, mixed>  $data */
    public function update(GoodsReceipt $gr, array $data, User $user): GoodsReceipt
    {
        return DB::transaction(function () use ($gr, $data, $user) {
            $gr = $this->kunciDraft($gr, 'diubah');
            $poLama = $gr->purchase_order_id === null ? null : (int) $gr->purchase_order_id;
            if ($data['purchase_order_id'] !== $poLama) {
                throw ValidationException::withMessages(['poId' => 'Sumber penerimaan (PO) tidak dapat diganti. Batalkan draft ini dan buat penerimaan baru.']);
            }
            [$header, $items] = $this->siapkan($data);

            $gr->fill([...$header, 'updated_by' => $user->id])->save();
            $gr->items()->delete();
            $gr->items()->createMany($items);
            AuditLogService::record($user->id, 'goods_receipt.update', "Penerimaan barang {$gr->nomor} diubah.", null, ['id' => $gr->id]);

            return $gr->refresh();
        });
    }

    /** Posting draft: stok bertambah per batch dan PO (bila ada) diperbarui. */
    public function posting(GoodsReceipt $gr, User $user): GoodsReceipt
    {
        return DB::transaction(function () use ($gr, $user) {
            $gr = $this->kunciDraft($gr, 'diposting');
            $gr->load('items.product:id,name,is_active');
            if ($gr->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Draft tidak memiliki batch untuk diposting.']);
            }

            $po = null;
            if ($gr->purchase_order_id !== null) {
                $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($gr->purchase_order_id);
                $this->periksaPoBisaDiterima($po);
                $itemPo = PurchaseOrderItem::query()->where('purchase_order_id', $po->id)->lockForUpdate()->get()->keyBy('id');
                $this->periksaSisa($gr->items->map(fn (GoodsReceiptItem $i) => [
                    'purchase_order_item_id' => $i->purchase_order_item_id, 'jumlah' => $i->jumlah,
                ])->all(), $itemPo);
            }

            foreach ($gr->items as $item) {
                StockLedger::create([
                    'gudang' => $gr->gudang,
                    'drug_product_id' => $item->drug_product_id,
                    'satuan' => $item->satuan,
                    'nomor_batch' => $item->nomor_batch,
                    'tanggal_kedaluwarsa' => $item->tanggal_kedaluwarsa,
                    'jumlah' => $item->jumlah,
                    'jenis' => 'penerimaan',
                    'sumber_type' => 'goods_receipt_item',
                    'sumber_id' => $item->id,
                    'user_id' => $user->id,
                ]);
            }

            if ($po !== null) {
                foreach ($gr->items->groupBy('purchase_order_item_id') as $poItemId => $baris) {
                    $itemPo[(int) $poItemId]->increment('jumlah_diterima', (int) $baris->sum('jumlah'));
                }
                $lengkap = $itemPo->every(fn (PurchaseOrderItem $i) => $i->jumlah_diterima >= $i->jumlah_dipesan);
                $po->forceFill(['status' => $lengkap ? StatusPesanan::DiterimaPenuh : StatusPesanan::DiterimaSebagian, 'updated_by' => $user->id])->save();
                $po->logs()->create(['aksi' => AksiPesanan::Diterima, 'user_id' => $user->id, 'catatan' => $gr->nomor]);
            }

            $gr->forceFill(['status' => StatusPenerimaan::Diposting, 'diposting_at' => now(), 'diposting_by' => $user->id, 'updated_by' => $user->id])->save();
            AuditLogService::record($user->id, 'goods_receipt.post', "Penerimaan barang {$gr->nomor} diposting ke persediaan.", null, [
                'id' => $gr->id, 'purchase_order_id' => $gr->purchase_order_id, 'batch' => $gr->items->count(),
            ]);

            return $gr->refresh();
        });
    }

    public function batalkan(GoodsReceipt $gr, User $user, string $alasan): GoodsReceipt
    {
        return DB::transaction(function () use ($gr, $user, $alasan) {
            $gr = $this->kunciDraft($gr, 'dibatalkan');
            $gr->forceFill(['status' => StatusPenerimaan::Dibatalkan, 'dibatalkan_at' => now(), 'alasan_batal' => $alasan, 'updated_by' => $user->id])->save();
            AuditLogService::record($user->id, 'goods_receipt.cancel', "Draft penerimaan {$gr->nomor} dibatalkan.", null, ['id' => $gr->id]);

            return $gr->refresh();
        });
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Validasi isi dokumen dan lengkapi kolom turunan (pemasok dari PO; produk/satuan/harga dari item PO).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function siapkan(array $data): array
    {
        $header = collect($data)->except('items')->all();
        $items = $data['items'];

        if ($data['purchase_order_id'] !== null) {
            $po = PurchaseOrder::query()->with('items')->find($data['purchase_order_id']);
            if ($po === null) {
                throw ValidationException::withMessages(['poId' => 'PO tidak ditemukan.']);
            }
            $this->periksaPoBisaDiterima($po);
            $header['supplier_id'] = $po->supplier_id;
            $itemPo = $po->items->keyBy('id');

            foreach ($items as $i => $item) {
                $baris = $itemPo[$item['purchase_order_item_id']] ?? null;
                if ($baris === null) {
                    throw ValidationException::withMessages(["items.{$i}.poItemId" => "Item bukan bagian dari {$po->nomor}."]);
                }
                $items[$i] = [...$item, 'drug_product_id' => $baris->drug_product_id, 'satuan' => $baris->satuan, 'harga_satuan' => $baris->harga_satuan];
            }
            $this->periksaSisa($items, $itemPo);
        } else {
            if (! Supplier::query()->whereKey($header['supplier_id'])->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['pemasokId' => 'Pemasok tidak ditemukan atau sedang diarsipkan.']);
            }
            $items = $this->bakuTanpaPo($items);
        }

        $kunci = [];
        foreach ($items as $i => $item) {
            $k = $item['drug_product_id'].'|'.mb_strtolower($item['satuan']).'|'.$item['nomor_batch'];
            if (isset($kunci[$k])) {
                throw ValidationException::withMessages(["items.{$i}.nomorBatch" => "Batch {$item['nomor_batch']} untuk produk & satuan yang sama sudah ada. Gabungkan jumlahnya dalam satu baris."]);
            }
            $kunci[$k] = true;
        }

        return [$header, array_values($items)];
    }

    /**
     * Tanpa PO: produk harus aktif dan satuan = satuan dasar/kemasan aktif produk (penulisan baku).
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function bakuTanpaPo(array $items): array
    {
        $produk = DrugProduct::query()->with(['packagings' => fn ($q) => $q->where('is_active', true)])
            ->whereIn('id', array_column($items, 'drug_product_id'))->get()->keyBy('id');

        foreach ($items as $i => $item) {
            $p = $produk[$item['drug_product_id']] ?? null;
            if ($p === null || ! $p->is_active) {
                throw ValidationException::withMessages(["items.{$i}.produkId" => 'Produk tidak ditemukan atau nonaktif di Master Produk.']);
            }
            $satuan = $this->mapping->satuanProduk($p);
            $cocok = collect($satuan)->first(fn ($s) => mb_strtolower($s) === mb_strtolower((string) $item['satuan']));
            if ($satuan !== [] && $cocok === null) {
                throw ValidationException::withMessages(["items.{$i}.satuan" => 'Satuan harus salah satu dari: '.implode(', ', $satuan).'.']);
            }
            $items[$i] = [...$item, 'satuan' => $cocok ?? $item['satuan']];
        }

        return $items;
    }

    private function periksaPoBisaDiterima(PurchaseOrder $po): void
    {
        if (! $po->status->bisaDiterima()) {
            throw ValidationException::withMessages(['poId' => "{$po->nomor} berstatus {$po->status->label()}: hanya PO Disetujui atau Diterima Sebagian yang dapat diterima."]);
        }
    }

    /**
     * Total jumlah per item PO dalam dokumen ini tidak boleh melebihi sisa (dipesan - sudah diterima).
     *
     * @param  list<array<string, mixed>>  $items
     * @param  Collection<int, PurchaseOrderItem>  $itemPo
     */
    private function periksaSisa(array $items, Collection $itemPo): void
    {
        $total = [];
        foreach ($items as $i => $item) {
            $id = (int) $item['purchase_order_item_id'];
            $total[$id] = ($total[$id] ?? 0) + (int) $item['jumlah'];
            $baris = $itemPo[$id];
            $sisa = max(0, $baris->jumlah_dipesan - $baris->jumlah_diterima);
            if ($total[$id] > $sisa) {
                throw ValidationException::withMessages(["items.{$i}.jumlah" => "Melebihi sisa pesanan ({$sisa} {$baris->satuan})."]);
            }
        }
    }

    private function kunciDraft(GoodsReceipt $gr, string $aksi): GoodsReceipt
    {
        $gr = GoodsReceipt::query()->lockForUpdate()->findOrFail($gr->id);
        if ($gr->status !== StatusPenerimaan::Draft) {
            throw ValidationException::withMessages(['status' => "Hanya draft yang dapat {$aksi} (status saat ini: {$gr->status->label()})."]);
        }

        return $gr;
    }

    /** PO yang masih bisa diterima beserta sisa per item (untuk form "Dengan PO"). */
    private function poSiap(): array
    {
        $po = PurchaseOrder::query()
            ->whereIn('status', [StatusPesanan::Disetujui->value, StatusPesanan::DiterimaSebagian->value])
            ->with(['items.product:id,kode_lokal,name', 'supplier:id,kode,nama'])
            ->orderByDesc('diputuskan_at')->orderByDesc('id')->limit(100)->get();

        return $po->map(fn (PurchaseOrder $p) => [
            'id' => (string) $p->id,
            'nomor' => $p->nomor,
            'status' => $p->status->value,
            'statusLabel' => $p->status->label(),
            'pemasok' => ['id' => (string) $p->supplier_id, 'kode' => $p->supplier?->kode ?? '', 'nama' => $p->supplier?->nama ?? ''],
            'gudang' => $p->gudang,
            'items' => $p->items->map(fn (PurchaseOrderItem $i) => [
                'id' => (string) $i->id,
                'produkId' => (string) $i->drug_product_id,
                'kodeProduk' => $i->product?->kode_lokal ?? '',
                'namaProduk' => $i->product?->name ?? '',
                'satuan' => $i->satuan,
                'dipesan' => $i->jumlah_dipesan,
                'diterima' => $i->jumlah_diterima,
                'sisa' => max(0, $i->jumlah_dipesan - $i->jumlah_diterima),
            ])->values()->all(),
        ])->values()->all();
    }
}
