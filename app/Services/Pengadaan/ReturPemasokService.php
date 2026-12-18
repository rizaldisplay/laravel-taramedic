<?php

namespace App\Services\Pengadaan;

use App\Actions\Approval\ApprovalRouting;
use App\Actions\Approval\CancelApprovalRequest;
use App\Actions\Approval\ResubmitApprovalRequest;
use App\Actions\Approval\SubmitApprovalRequest;
use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\JenisDokumen;
use App\Enums\Approval\Keputusan;
use App\Enums\Pengadaan\AksiRetur;
use App\Enums\Pengadaan\StatusPenerimaan;
use App\Enums\Pengadaan\StatusRetur;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalRequest;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\StockLedger;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Persediaan\StokService;
use App\Support\Sequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Retur Pemasok. Alur status:
 *   draft --ajukan--> menunggu_persetujuan --(Pusat Persetujuan, jenis retur_pemasok)--> disetujui | ditolak
 *   menunggu_persetujuan --tarik / dikembalikan--> draft
 * Retur selalu dari satu penerimaan (GR) yang sudah diposting; batas per batch:
 *   jumlah <= diterima di GR - retur lain (menunggu/disetujui) untuk item GR yang sama, dan
 *   jumlah <= stok tersedia batch di gudang GR (saldo ledger - cadangan retur lain yang menunggu).
 * Saat diajukan, jumlahnya dicadangkan; saat disetujui, stok dikurangi (stock_ledger negatif). PO tidak diubah:
 * barang pengganti dicatat sebagai penerimaan baru. Status hanya diubah listener SinkronReturPemasok setelah diajukan.
 */
final class ReturPemasokService
{
    public const MAKS_ITEM = 100;

    public function __construct(private readonly StokService $stok) {}

    /** @param  array{search: ?string, status: ?string, nomor: ?string}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return SupplierReturn::query()
            ->with(['items.product:id,kode_lokal,name', 'logs.user:id,name', 'penerimaan:id,nomor', 'supplier:id,kode,nama',
                'pembuat:id,name', 'approval:id,nomor,status,tahap_aktif'])
            ->when($f['nomor'], fn ($q, $n) => $q->where('nomor', $n))
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, int> jumlah per status + total */
    public function ringkasan(): array
    {
        $per = SupplierReturn::query()->selectRaw('status, COUNT(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');
        $hasil = ['total' => (int) $per->sum()];
        foreach (StatusRetur::cases() as $s) {
            $hasil[$s->value] = (int) ($per[$s->value] ?? 0);
        }

        return $hasil;
    }

    /** @return array{grSiap: list<array<string, mixed>>, alurPersetujuanAktif: bool} */
    public function opsi(): array
    {
        try {
            app(ApprovalRouting::class)->versionFor(JenisDokumen::ReturPemasok);
            $alurAktif = true;
        } catch (ApprovalException) {
            $alurAktif = false;
        }

        $grs = GoodsReceipt::query()->where('status', StatusPenerimaan::Diposting->value)
            ->with(['items.product:id,kode_lokal,name', 'supplier:id,kode,nama', 'pesanan:id,nomor'])
            ->orderByDesc('diposting_at')->orderByDesc('id')->limit(100)->get();

        $siap = [];
        foreach ($grs as $gr) {
            $items = $gr->items->map(fn (GoodsReceiptItem $i) => [
                'id' => (string) $i->id,
                'produkId' => (string) $i->drug_product_id,
                'kodeProduk' => $i->product?->kode_lokal ?? '',
                'namaProduk' => $i->product?->name ?? '',
                'satuan' => $i->satuan,
                'nomorBatch' => $i->nomor_batch,
                'tanggalKedaluwarsa' => $i->tanggal_kedaluwarsa?->format('Y-m-d'),
                'diterima' => $i->jumlah,
                'bisaDiretur' => $this->batasItem($gr, $i, null),
            ])->filter(fn ($i) => $i['bisaDiretur'] > 0)->values()->all();
            if ($items === []) {
                continue;
            }
            $siap[] = [
                'id' => (string) $gr->id,
                'nomor' => $gr->nomor,
                'pesanan' => $gr->pesanan?->nomor,
                'pemasok' => ['id' => (string) $gr->supplier_id, 'kode' => $gr->supplier?->kode ?? '', 'nama' => $gr->supplier?->nama ?? ''],
                'gudang' => $gr->gudang,
                'tanggalTerima' => $gr->tanggal_terima?->format('Y-m-d'),
                'items' => $items,
            ];
        }

        return ['grSiap' => $siap, 'alurPersetujuanAktif' => $alurAktif];
    }

    /** @param  array<string, mixed>  $data  goods_receipt_id, catatan, items[{goods_receipt_item_id, jumlah, alasan}] */
    public function create(array $data, User $user, bool $ajukan): SupplierReturn
    {
        $retur = DB::transaction(function () use ($data, $user) {
            $gr = $this->kunciPenerimaan((int) $data['goods_receipt_id']);
            $items = $this->siapkan($gr, $data['items'], null);
            $tanggal = now()->format('Ymd');

            $retur = SupplierReturn::create([
                'nomor' => sprintf('RTR-%s-%04d', $tanggal, Sequence::next('retur_pemasok:'.$tanggal)),
                'goods_receipt_id' => $gr->id,
                'supplier_id' => $gr->supplier_id,
                'gudang' => $gr->gudang,
                'catatan' => $data['catatan'],
                'status' => StatusRetur::Draft,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $retur->items()->createMany($items);
            $retur->logs()->create(['aksi' => AksiRetur::Dibuat, 'user_id' => $user->id, 'catatan' => "Dari penerimaan {$gr->nomor}"]);
            AuditLogService::record($user->id, 'supplier_return.create', "Retur pemasok {$retur->nomor} dibuat.", null, [
                'id' => $retur->id, 'goods_receipt_id' => $gr->id,
            ]);

            return $retur;
        });

        return $ajukan ? $this->ajukan($retur, $user, null) : $retur;
    }

    /** @param  array<string, mixed>  $data */
    public function update(SupplierReturn $retur, array $data, User $user): SupplierReturn
    {
        return DB::transaction(function () use ($retur, $data, $user) {
            $retur = $this->kunciDraft($retur, 'diubah');
            if ((int) $data['goods_receipt_id'] !== (int) $retur->goods_receipt_id) {
                throw ValidationException::withMessages(['penerimaanId' => 'Penerimaan asal tidak dapat diganti. Hapus draft ini dan buat retur baru.']);
            }
            $gr = $this->kunciPenerimaan((int) $retur->goods_receipt_id);
            $items = $this->siapkan($gr, $data['items'], $retur->id);

            $retur->fill(['catatan' => $data['catatan'], 'updated_by' => $user->id])->save();
            $retur->items()->delete();
            $retur->items()->createMany($items);
            $retur->logs()->create(['aksi' => AksiRetur::Diubah, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'supplier_return.update', "Retur pemasok {$retur->nomor} diubah.", null, ['id' => $retur->id]);

            return $retur;
        });
    }

    public function delete(SupplierReturn $retur, User $user): void
    {
        DB::transaction(function () use ($retur, $user) {
            $retur = $this->kunciDraft($retur, 'dihapus');
            if ($retur->approval?->status === ApprovalStatus::Dikembalikan) {
                app(CancelApprovalRequest::class)->handle($retur->approval, $user, 'Draft retur dihapus pengaju.');
            }
            AuditLogService::record($user->id, 'supplier_return.delete', "Retur pemasok {$retur->nomor} dihapus.", null, ['id' => $retur->id, 'nomor' => $retur->nomor]);
            $retur->delete();
        });
    }

    /** Ajukan draft ke Pusat Persetujuan (atau ajukan ulang yang dikembalikan). Jumlah dicek ulang dan dicadangkan. */
    public function ajukan(SupplierReturn $retur, User $user, ?string $catatan): SupplierReturn
    {
        return DB::transaction(function () use ($retur, $user, $catatan) {
            $retur = $this->kunciDraft($retur, 'diajukan');
            $gr = $this->kunciPenerimaan((int) $retur->goods_receipt_id);
            $retur->load(['items', 'items.product:id,name', 'approval', 'supplier']);
            if ($retur->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Tambahkan minimal satu batch sebelum mengajukan.']);
            }
            // Cek ulang di dalam kunci: stok/penerimaan bisa berubah sejak draft disimpan.
            $this->siapkan($gr, $retur->items->map(fn (SupplierReturnItem $i) => [
                'goods_receipt_item_id' => $i->goods_receipt_item_id, 'jumlah' => $i->jumlah, 'alasan' => $i->alasan,
            ])->all(), $retur->id);
            $isi = $this->isiPengajuan($retur, $gr);

            if ($retur->approval?->status === ApprovalStatus::Dikembalikan && $retur->approval->pengaju_id === $user->id) {
                $retur->approval->update(['judul' => $isi['judul'], 'ringkasan' => $isi['ringkasan'], 'unit_pengaju' => $isi['unitPengaju']]);
                // Status retur diselaraskan listener (event ApprovalRequestResubmitted).
                app(ResubmitApprovalRequest::class)->handle($retur->approval, $user, $catatan);
            } else {
                $approval = app(SubmitApprovalRequest::class)->handle(JenisDokumen::ReturPemasok, $user, $isi, $retur);
                if ($catatan !== null) {
                    $approval->logs()->reorder('id', 'desc')->first()?->update(['catatan' => $catatan]);
                }
                $retur->forceFill([
                    'status' => StatusRetur::MenungguPersetujuan, 'approval_request_id' => $approval->id,
                    'diajukan_at' => now(), 'diputuskan_at' => null, 'updated_by' => $user->id,
                ])->save();
                $retur->logs()->create(['aksi' => AksiRetur::Diajukan, 'user_id' => $user->id, 'catatan' => $catatan]);
            }
            AuditLogService::record($user->id, 'supplier_return.submit', "Retur pemasok {$retur->nomor} diajukan.", null, ['id' => $retur->id]);

            return $retur->refresh();
        });
    }

    /** Tarik pengajuan yang masih menunggu; retur kembali menjadi draft dan cadangan stok dilepas. */
    public function tarik(SupplierReturn $retur, User $user, ?string $catatan): SupplierReturn
    {
        return DB::transaction(function () use ($retur, $user, $catatan) {
            $retur = SupplierReturn::query()->with('approval')->lockForUpdate()->findOrFail($retur->id);
            if ($retur->status !== StatusRetur::MenungguPersetujuan) {
                throw ValidationException::withMessages(['status' => "Retur berstatus {$retur->status->label()} tidak dapat ditarik."]);
            }
            if ($retur->approval && ! $retur->approval->status->isFinal()) {
                app(CancelApprovalRequest::class)->handle($retur->approval, $user, $catatan);
            } else {
                $this->keDraft($retur, AksiRetur::Ditarik, $user->id, $catatan);
            }
            AuditLogService::record($user->id, 'supplier_return.withdraw', "Pengajuan retur {$retur->nomor} ditarik.", null, ['id' => $retur->id]);

            return $retur->refresh();
        });
    }

    // --- Sinkron dari Pusat Persetujuan (dipanggil listener) -----------------------------------------

    public function sinkronKeputusan(ApprovalRequest $approval, Keputusan $keputusan): void
    {
        $this->sinkron($approval, StatusRetur::MenungguPersetujuan, function (SupplierReturn $retur, ?int $userId, ?string $catatan) use ($keputusan) {
            if ($keputusan === Keputusan::Kembalikan) {
                $this->keDraft($retur, AksiRetur::Dikembalikan, $userId, $catatan);

                return;
            }
            if ($keputusan === Keputusan::Tolak) {
                $retur->forceFill(['status' => StatusRetur::Ditolak, 'diputuskan_at' => now()])->save();
                $retur->logs()->create(['aksi' => AksiRetur::Ditolak, 'user_id' => $userId, 'catatan' => $catatan]);

                return;
            }

            // Disetujui: stok sudah dicadangkan sejak diajukan, jadi pengurangan ini tidak bisa membuat saldo minus.
            foreach ($retur->items as $item) {
                StockLedger::create([
                    'gudang' => $retur->gudang,
                    'drug_product_id' => $item->drug_product_id,
                    'satuan' => $item->satuan,
                    'nomor_batch' => $item->nomor_batch,
                    'tanggal_kedaluwarsa' => $item->tanggal_kedaluwarsa,
                    'jumlah' => -$item->jumlah,
                    'jenis' => 'retur_pemasok',
                    'sumber_type' => 'supplier_return_item',
                    'sumber_id' => $item->id,
                    'user_id' => $userId,
                ]);
            }
            $retur->forceFill(['status' => StatusRetur::Disetujui, 'diputuskan_at' => now()])->save();
            $retur->logs()->create(['aksi' => AksiRetur::Disetujui, 'user_id' => $userId, 'catatan' => $catatan]);
            AuditLogService::record($userId, 'supplier_return.approved', "Retur pemasok {$retur->nomor} disetujui; stok dikurangi.", null, [
                'id' => $retur->id, 'batch' => $retur->items->count(),
            ]);
        });
    }

    public function sinkronPembatalan(ApprovalRequest $approval): void
    {
        $this->sinkron($approval, StatusRetur::MenungguPersetujuan, fn (SupplierReturn $r, ?int $userId, ?string $catatan) => $this->keDraft($r, AksiRetur::Ditarik, $userId, $catatan));
    }

    public function sinkronPengajuanUlang(ApprovalRequest $approval): void
    {
        $this->sinkron($approval, StatusRetur::Draft, function (SupplierReturn $retur, ?int $userId, ?string $catatan) {
            $retur->forceFill(['status' => StatusRetur::MenungguPersetujuan, 'diajukan_at' => now()])->save();
            $retur->logs()->create(['aksi' => AksiRetur::Diajukan, 'user_id' => $userId, 'catatan' => $catatan]);
        });
    }

    // ---------------------------------------------------------------------------------------------

    /** @param  callable(SupplierReturn, ?int, ?string): void  $ubah */
    private function sinkron(ApprovalRequest $approval, StatusRetur $harus, callable $ubah): void
    {
        if ($approval->jenis_dokumen !== JenisDokumen::ReturPemasok) {
            return;
        }
        DB::transaction(function () use ($approval, $harus, $ubah) {
            $retur = SupplierReturn::query()->with('items')->where('approval_request_id', $approval->id)->lockForUpdate()->first();
            if ($retur === null || $retur->status !== $harus) {
                return;
            }
            $log = $approval->logs()->reorder('id', 'desc')->first();
            $ubah($retur, $log?->user_id, $log?->catatan);
        });
    }

    private function keDraft(SupplierReturn $retur, AksiRetur $aksi, ?int $userId, ?string $catatan): void
    {
        $retur->forceFill(['status' => StatusRetur::Draft, 'diputuskan_at' => null])->save();
        $retur->logs()->create(['aksi' => $aksi, 'user_id' => $userId, 'catatan' => $catatan]);
    }

    private function kunciDraft(SupplierReturn $retur, string $aksi): SupplierReturn
    {
        $retur = SupplierReturn::query()->with('approval')->lockForUpdate()->findOrFail($retur->id);
        if ($retur->status !== StatusRetur::Draft) {
            throw ValidationException::withMessages(['status' => "Hanya draft yang dapat {$aksi} (status saat ini: {$retur->status->label()})."]);
        }

        return $retur;
    }

    /** Kunci baris GR: pengajuan retur serentak dari penerimaan yang sama berjalan bergantian. */
    private function kunciPenerimaan(int $id): GoodsReceipt
    {
        $gr = GoodsReceipt::query()->with('items')->lockForUpdate()->find($id);
        if ($gr === null || $gr->status !== StatusPenerimaan::Diposting) {
            throw ValidationException::withMessages(['penerimaanId' => 'Hanya penerimaan yang sudah diposting yang dapat diretur.']);
        }

        return $gr;
    }

    /**
     * Validasi baris retur dan salin produk/satuan/batch dari item GR.
     *
     * @param  list<array{goods_receipt_item_id: int, jumlah: int, alasan: string}>  $items
     * @return list<array<string, mixed>>
     */
    private function siapkan(GoodsReceipt $gr, array $items, ?int $kecualiReturId): array
    {
        $itemGr = $gr->items->keyBy('id');
        $hasil = [];
        $dipakai = [];

        foreach (array_values($items) as $i => $item) {
            $baris = $itemGr[(int) $item['goods_receipt_item_id']] ?? null;
            if ($baris === null) {
                throw ValidationException::withMessages(["items.{$i}.penerimaanItemId" => "Batch bukan bagian dari {$gr->nomor}."]);
            }
            if (isset($dipakai[$baris->id])) {
                throw ValidationException::withMessages(["items.{$i}.penerimaanItemId" => "Batch {$baris->nomor_batch} sudah ada di daftar retur."]);
            }
            $dipakai[$baris->id] = true;

            $batas = $this->batasItem($gr, $baris, $kecualiReturId);
            if ((int) $item['jumlah'] > $batas) {
                throw ValidationException::withMessages(["items.{$i}.jumlah" => "Melebihi jumlah yang bisa diretur ({$batas} {$baris->satuan}): dibatasi jumlah diterima, retur lain, dan stok batch di {$gr->gudang}."]);
            }

            $hasil[] = [
                'goods_receipt_item_id' => $baris->id,
                'drug_product_id' => $baris->drug_product_id,
                'satuan' => $baris->satuan,
                'nomor_batch' => $baris->nomor_batch,
                'tanggal_kedaluwarsa' => $baris->tanggal_kedaluwarsa,
                'jumlah' => (int) $item['jumlah'],
                'alasan' => $item['alasan'],
            ];
        }

        return $hasil;
    }

    /** Jumlah maksimum yang masih bisa diretur dari satu item GR (tidak menghitung retur $kecualiReturId). */
    private function batasItem(GoodsReceipt $gr, GoodsReceiptItem $baris, ?int $kecualiReturId): int
    {
        $sudah = (int) SupplierReturnItem::query()->where('goods_receipt_item_id', $baris->id)
            ->whereHas('retur', fn ($q) => $q->whereIn('status', StatusRetur::memakaiJatah())
                ->when($kecualiReturId, fn ($q, $id) => $q->whereKeyNot($id)))
            ->sum('jumlah');
        $sisaPenerimaan = max(0, $baris->jumlah - $sudah);
        $stok = $this->stok->tersedia($gr->gudang, $baris->drug_product_id, $baris->satuan, $baris->nomor_batch, $kecualiReturId);

        return min($sisaPenerimaan, $stok);
    }

    /** @return array{nomorDokumen: string, judul: string, ringkasan: string, unitPengaju: string, tautan: string} */
    private function isiPengajuan(SupplierReturn $retur, GoodsReceipt $gr): array
    {
        $daftar = $retur->items->map(fn (SupplierReturnItem $i) => ($i->product?->name ?? 'Produk')." {$i->jumlah} {$i->satuan} (batch {$i->nomor_batch}: {$i->alasan})")->implode('; ');

        return [
            'nomorDokumen' => $retur->nomor,
            'judul' => mb_substr("Retur ke {$retur->supplier->nama} dari {$gr->nomor}", 0, 200),
            'ringkasan' => mb_substr("{$retur->items->count()} batch dari gudang {$retur->gudang}. Item: {$daftar}.", 0, 2000),
            'unitPengaju' => mb_substr($retur->gudang, 0, 120),
            'tautan' => '/retur-pemasok?nomor='.rawurlencode($retur->nomor),
        ];
    }
}
