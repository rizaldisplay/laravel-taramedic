<?php

namespace App\Services\Persediaan;

use App\Actions\Approval\ApprovalRouting;
use App\Actions\Approval\CancelApprovalRequest;
use App\Actions\Approval\ResubmitApprovalRequest;
use App\Actions\Approval\SubmitApprovalRequest;
use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\JenisDokumen;
use App\Enums\Approval\Keputusan;
use App\Enums\Persediaan\AksiDokumenStok;
use App\Enums\Persediaan\JenisTransaksiStok;
use App\Enums\Persediaan\StatusDokumenStok;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalRequest;
use App\Models\DrugProduct;
use App\Models\StockDocument;
use App\Models\StockDocumentItem;
use App\Models\StockLedger;
use App\Models\StockLot;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\Pengadaan\MappingProdukPemasokService;
use App\Support\Sequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Persediaan > Transaksi Stok. Satu dokumen = satu jenis (JenisTransaksiStok) di satu gudang, untuk satu area
 * (obat | alkes_bmhp, menurut kelas produk). Alur:
 *   saldo awal, pengeluaran, transfer : draft --posting--> diposting (stock_ledger ditulis langsung)
 *   opname, koreksi (penyesuaian_stok) dan pemusnahan (pemusnahan_obat):
 *     draft --ajukan--> menunggu_persetujuan --(Pusat Persetujuan)--> diposting | ditolak
 *     menunggu_persetujuan --tarik / dikembalikan--> draft
 * Pengurangan selalu dibatasi stok tersedia (StokService::tersedia, cadangan lain dihormati) dan dicek ulang di dalam
 * kunci lot (stock_lots) saat posting/diajukan. Pengurangan yang menunggu persetujuan dicadangkan
 * (StokService::dicadangkanDokumen) sehingga penerapan oleh listener SinkronTransaksiStok tidak bisa membuat saldo minus.
 * Opname menyimpan stok fisik; stok sistem di-snapshot saat diajukan dan selisihnya (fisik - sistem) yang diterapkan.
 */
final class TransaksiStokService
{
    public const MAKS_ITEM = 200;

    public function __construct(
        private readonly StokService $stok,
        private readonly SaldoBatchService $saldo,
        private readonly MappingProdukPemasokService $mapping,
    ) {}

    /** @return list<string> kelas produk untuk area */
    public static function kelasArea(string $area): array
    {
        return array_map(fn ($k) => $k->value, ItemPersediaanService::JENIS[$area] ?? []);
    }

    /** @param  array{search: ?string, status: ?string, jenis: ?string, area: ?string, nomor: ?string, persetujuan: bool}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return StockDocument::query()
            ->with(['items.product:id,kode_lokal,name,kelas', 'logs.user:id,name', 'pembuat:id,name', 'pemosting:id,name',
                'approval:id,nomor,status,tahap_aktif'])
            ->withCount('items')
            ->when($f['nomor'], fn ($q, $n) => $q->where('nomor', $n))
            ->when($f['area'], fn ($q, $a) => $q->where('area', $a))
            ->when($f['jenis'], fn ($q, $j) => $q->where('jenis', $j))
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($f['persetujuan'], fn ($q) => $q->whereIn('jenis', self::jenisPersetujuan()))
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, int> jumlah per status (+ total, menungguPersetujuan per area) */
    public function ringkasan(?string $area): array
    {
        $per = StockDocument::query()->when($area, fn ($q, $a) => $q->where('area', $a))
            ->selectRaw('status, COUNT(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');
        $hasil = ['total' => (int) $per->sum()];
        foreach (StatusDokumenStok::cases() as $s) {
            $hasil[$s->value] = (int) ($per[$s->value] ?? 0);
        }

        return $hasil;
    }

    /**
     * Antrean persetujuan: jumlah dokumen menunggu per jenis (opname, koreksi, pemusnahan) + per area + total.
     * Mengikuti filter area & pencarian, tidak mengikuti filter jenis (pill = filter jenis).
     *
     * @return array{total: int, jenis: array<string, int>, area: array<string, int>}
     */
    public function ringkasanPersetujuan(?string $area, ?string $search): array
    {
        $dasar = StockDocument::query()->where('status', StatusDokumenStok::MenungguPersetujuan->value)
            ->whereIn('jenis', self::jenisPersetujuan())
            ->when($search, fn ($q, $s) => $q->search($s));
        $perJenis = (clone $dasar)->when($area, fn ($q, $a) => $q->where('area', $a))
            ->selectRaw('jenis, COUNT(*) as jumlah')->groupBy('jenis')->pluck('jumlah', 'jenis');
        $perArea = (clone $dasar)->selectRaw('area, COUNT(*) as jumlah')->groupBy('area')->pluck('jumlah', 'area');

        $jenis = [];
        foreach (self::jenisPersetujuan() as $j) {
            $jenis[$j] = (int) ($perJenis[$j] ?? 0);
        }

        return [
            'total' => array_sum($jenis),
            'jenis' => $jenis,
            'area' => ['obat' => (int) ($perArea['obat'] ?? 0), 'alkes_bmhp' => (int) ($perArea['alkes_bmhp'] ?? 0)],
        ];
    }

    /** @return array<string, mixed> */
    public function opsi(): array
    {
        $alur = [];
        foreach ([JenisDokumen::PenyesuaianStok, JenisDokumen::PemusnahanObat] as $j) {
            try {
                app(ApprovalRouting::class)->versionFor($j);
                $alur[$j->value] = true;
            } catch (ApprovalException) {
                $alur[$j->value] = false;
            }
        }

        return [
            'gudang' => Warehouse::namaAktif(),
            'jenis' => array_map(fn (JenisTransaksiStok $j) => [
                'value' => $j->value,
                'label' => $j->label(),
                'butuhPersetujuan' => $j->jenisPersetujuan() !== null,
                'alurAktif' => $j->jenisPersetujuan() === null || $alur[$j->jenisPersetujuan()->value],
                'wajibAlasan' => $j->wajibAlasan(),
            ], JenisTransaksiStok::cases()),
            'status' => array_map(fn (StatusDokumenStok $s) => ['value' => $s->value, 'label' => $s->label()], StatusDokumenStok::cases()),
        ];
    }

    /**
     * Lot bersaldo di gudang untuk dipilih di baris dokumen; `bisaDikurangi` = saldo - cadangan (tanpa melihat kelayakan,
     * karena pemusnahan/koreksi boleh mengambil lot diblokir/kedaluwarsa).
     *
     * @return list<array<string, mixed>>
     */
    public function lot(string $gudang, string $area, ?string $search, int $limit): array
    {
        [, $baris] = $this->saldo->list(['search' => $search, 'gudang' => $gudang, 'saldoNol' => false, 'kelas' => self::kelasArea($area)], 1, $limit);

        return array_map(fn ($b) => [...$b, 'bisaDikurangi' => max(0, $b['fisik'] - $b['ditahan'])], $baris);
    }

    /** Produk aktif area ini untuk saldo awal. @return list<array<string, mixed>> */
    public function produk(string $area, ?string $search): array
    {
        return DrugProduct::query()->with(['packagings' => fn ($q) => $q->where('is_active', true)])
            ->where('is_active', true)->whereIn('kelas', self::kelasArea($area))
            ->when($search, fn ($q, $s) => $q->search($s))
            ->orderBy('name')->limit(20)->get()
            ->map(fn (DrugProduct $p) => [
                'id' => (string) $p->id, 'kode' => $p->kode_lokal, 'nama' => $p->name, 'kelas' => $p->kelas,
                'satuan' => $this->mapping->satuanProduk($p),
            ])->values()->all();
    }

    /**
     * Mutasi buku stok (stock_ledger) terbaru, dengan nomor dokumen sumbernya.
     *
     * @param  array{area: ?string, gudang: ?string, search: ?string}  $f
     * @return array{0: LengthAwarePaginator, 1: list<array<string, mixed>>}
     */
    public function mutasi(array $f, int $page, int $perPage): array
    {
        $p = DB::table('stock_ledger as l')->join('drug_products as p', 'p.id', '=', 'l.drug_product_id')
            ->leftJoin('users as u', 'u.id', '=', 'l.user_id')
            ->when($f['area'], fn ($q, $a) => $q->whereIn('p.kelas', self::kelasArea($a)))
            ->when($f['gudang'], fn ($q, $g) => $q->where('l.gudang', $g))
            ->when($f['search'], function ($q, $s) {
                $like = '%'.addcslashes(mb_strtolower($s), '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(p.name) LIKE ?', [$like])->orWhereRaw('LOWER(p.kode_lokal) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(l.nomor_batch) LIKE ?', [$like]));
            })
            ->orderByDesc('l.created_at')->orderByDesc('l.id')
            ->select(['l.id', 'l.gudang', 'l.drug_product_id', 'l.satuan', 'l.nomor_batch', 'l.tanggal_kedaluwarsa', 'l.jumlah', 'l.jenis',
                'l.sumber_type', 'l.sumber_id', 'l.created_at', 'p.name as nama_produk', 'p.kode_lokal', 'u.name as nama_user'])
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = collect($p->items());
        $ids = fn (string $tipe) => $rows->where('sumber_type', $tipe)->pluck('sumber_id')->filter()->unique()->values()->all();
        $sumber = [
            'goods_receipt_item' => DB::table('goods_receipt_items as i')->join('goods_receipts as d', 'd.id', '=', 'i.goods_receipt_id')
                ->whereIn('i.id', $ids('goods_receipt_item'))->pluck('d.nomor', 'i.id'),
            'supplier_return_item' => DB::table('supplier_return_items as i')->join('supplier_returns as d', 'd.id', '=', 'i.supplier_return_id')
                ->whereIn('i.id', $ids('supplier_return_item'))->pluck('d.nomor', 'i.id'),
            'stock_document_item' => DB::table('stock_document_items as i')->join('stock_documents as d', 'd.id', '=', 'i.stock_document_id')
                ->whereIn('i.id', $ids('stock_document_item'))->pluck('d.nomor', 'i.id'),
        ];

        $data = $rows->map(fn ($r) => [
            'id' => (string) $r->id,
            'produk' => ['id' => (string) $r->drug_product_id, 'kode' => $r->kode_lokal ?? '', 'nama' => $r->nama_produk],
            'gudang' => $r->gudang,
            'satuan' => $r->satuan,
            'nomorBatch' => $r->nomor_batch,
            'tanggalKedaluwarsa' => $r->tanggal_kedaluwarsa ? substr((string) $r->tanggal_kedaluwarsa, 0, 10) : null,
            'jumlah' => (int) $r->jumlah,
            'jenis' => $r->jenis,
            'jenisLabel' => self::labelMutasi((string) $r->jenis),
            'dokumen' => isset($sumber[$r->sumber_type]) ? ($sumber[$r->sumber_type][$r->sumber_id] ?? null) : null,
            'aktor' => $r->nama_user,
            'waktu' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null,
        ])->values()->all();

        return [$p, $data];
    }

    // --- Dokumen -----------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $data  jenis, area, gudang, gudang_tujuan, tanggal, catatan, items[] */
    public function create(array $data, User $user, bool $proses): StockDocument
    {
        $jenis = JenisTransaksiStok::from($data['jenis']);

        // Satu transaksi: bila posting/pengajuan langsung gagal, draft juga tidak tersimpan (klien bisa mengulang).
        return DB::transaction(function () use ($data, $jenis, $user, $proses) {
            $header = $this->header($jenis, $data);
            $items = $this->siapkan($jenis, $header['area'], $header['gudang'], $header['gudang_tujuan'], $data['items']);
            $tanggal = now()->format('Ymd');

            $dok = StockDocument::create([
                ...$header,
                'nomor' => sprintf('%s-%s-%04d', $jenis->prefix(), $tanggal, Sequence::next('stok_'.$jenis->value.':'.$tanggal)),
                'jenis' => $jenis,
                'catatan' => $data['catatan'] ?? null,
                'tanggal' => $data['tanggal'],
                'status' => StatusDokumenStok::Draft,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $dok->items()->createMany($items);
            $dok->logs()->create(['aksi' => AksiDokumenStok::Dibuat, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'stock_document.create', "{$jenis->label()} {$dok->nomor} dibuat.", null, ['id' => $dok->id]);

            return $proses ? $this->proses($dok, $user, null) : $dok;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(StockDocument $dok, array $data, User $user): StockDocument
    {
        return DB::transaction(function () use ($dok, $data, $user) {
            $dok = $this->kunciDraft($dok, 'diubah');
            $header = $this->header($dok->jenis, [...$data, 'area' => $dok->area]);
            $items = $this->siapkan($dok->jenis, $dok->area, $header['gudang'], $header['gudang_tujuan'], $data['items']);

            $dok->fill([...$header, 'tanggal' => $data['tanggal'], 'catatan' => $data['catatan'] ?? null, 'updated_by' => $user->id])->save();
            $dok->items()->delete();
            $dok->items()->createMany($items);
            $dok->logs()->create(['aksi' => AksiDokumenStok::Diubah, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'stock_document.update', "Dokumen stok {$dok->nomor} diubah.", null, ['id' => $dok->id]);

            return $dok->refresh();
        });
    }

    public function delete(StockDocument $dok, User $user): void
    {
        DB::transaction(function () use ($dok, $user) {
            $dok = $this->kunciDraft($dok, 'dihapus');
            if ($dok->approval?->status === ApprovalStatus::Dikembalikan) {
                app(CancelApprovalRequest::class)->handle($dok->approval, $user, 'Draft dokumen stok dihapus pengaju.');
            }
            AuditLogService::record($user->id, 'stock_document.delete', "Draft dokumen stok {$dok->nomor} dihapus.", null, ['id' => $dok->id, 'nomor' => $dok->nomor]);
            $dok->delete();
        });
    }

    /** Posting langsung (saldo awal, pengeluaran, transfer) atau ajukan ke Pusat Persetujuan (opname, koreksi, pemusnahan). */
    public function proses(StockDocument $dok, User $user, ?string $catatan): StockDocument
    {
        return DB::transaction(function () use ($dok, $user, $catatan) {
            $dok = $this->kunciDraft($dok, $dok->jenis->jenisPersetujuan() ? 'diajukan' : 'diposting');
            $dok->load('items');
            if ($dok->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Tambahkan minimal satu baris sebelum memproses dokumen.']);
            }
            $this->kunciLot($dok);
            // Cek ulang di dalam kunci lot: saldo bisa berubah sejak draft disimpan. Opname: stok sistem di-snapshot di sini.
            $items = $this->siapkan($dok->jenis, $dok->area, $dok->gudang, $dok->gudang_tujuan, $dok->items->map(fn (StockDocumentItem $i) => [
                'drug_product_id' => $i->drug_product_id, 'satuan' => $i->satuan, 'nomor_batch' => $i->nomor_batch,
                'tanggal_kedaluwarsa' => $i->tanggal_kedaluwarsa?->format('Y-m-d'), 'jumlah' => $i->jumlah, 'stok_fisik' => $i->stok_fisik,
                'harga_satuan' => $i->harga_satuan, 'alasan' => $i->alasan,
            ])->all());
            $dok->items()->delete();
            $dok->items()->createMany($items);
            $dok->load(['items.product:id,name', 'approval']);

            $jenisPersetujuan = $dok->jenis->jenisPersetujuan();
            if ($jenisPersetujuan === null) {
                $this->tulisLedger($dok, $user->id);
                $dok->forceFill(['status' => StatusDokumenStok::Diposting, 'diposting_at' => now(), 'diposting_by' => $user->id, 'updated_by' => $user->id])->save();
                $dok->logs()->create(['aksi' => AksiDokumenStok::Diposting, 'user_id' => $user->id, 'catatan' => $catatan]);
                AuditLogService::record($user->id, 'stock_document.post', "{$dok->jenis->label()} {$dok->nomor} diposting.", null, ['id' => $dok->id, 'baris' => $dok->items->count()]);

                return $dok->refresh();
            }

            $isi = $this->isiPengajuan($dok);
            if ($dok->approval?->status === ApprovalStatus::Dikembalikan && $dok->approval->pengaju_id === $user->id) {
                $dok->approval->update(['judul' => $isi['judul'], 'ringkasan' => $isi['ringkasan'], 'unit_pengaju' => $isi['unitPengaju']]);
                // Status dokumen diselaraskan listener (event ApprovalRequestResubmitted).
                app(ResubmitApprovalRequest::class)->handle($dok->approval, $user, $catatan);
            } else {
                $approval = app(SubmitApprovalRequest::class)->handle($jenisPersetujuan, $user, $isi, $dok);
                if ($catatan !== null) {
                    $approval->logs()->reorder('id', 'desc')->first()?->update(['catatan' => $catatan]);
                }
                $dok->forceFill([
                    'status' => StatusDokumenStok::MenungguPersetujuan, 'approval_request_id' => $approval->id,
                    'diajukan_at' => now(), 'updated_by' => $user->id,
                ])->save();
                $dok->logs()->create(['aksi' => AksiDokumenStok::Diajukan, 'user_id' => $user->id, 'catatan' => $catatan]);
            }
            AuditLogService::record($user->id, 'stock_document.submit', "{$dok->jenis->label()} {$dok->nomor} diajukan.", null, ['id' => $dok->id]);

            return $dok->refresh();
        });
    }

    /** Tarik pengajuan yang masih menunggu; dokumen kembali menjadi draft dan cadangan stok dilepas. */
    public function tarik(StockDocument $dok, User $user, ?string $catatan): StockDocument
    {
        return DB::transaction(function () use ($dok, $user, $catatan) {
            $dok = StockDocument::query()->with('approval')->lockForUpdate()->findOrFail($dok->id);
            if ($dok->status !== StatusDokumenStok::MenungguPersetujuan) {
                throw ValidationException::withMessages(['status' => "Dokumen berstatus {$dok->status->label()} tidak dapat ditarik."]);
            }
            if ($dok->approval && ! $dok->approval->status->isFinal()) {
                app(CancelApprovalRequest::class)->handle($dok->approval, $user, $catatan);
            } else {
                $this->keDraft($dok, AksiDokumenStok::Ditarik, $user->id, $catatan);
            }
            AuditLogService::record($user->id, 'stock_document.withdraw', "Pengajuan {$dok->nomor} ditarik.", null, ['id' => $dok->id]);

            return $dok->refresh();
        });
    }

    // --- Sinkron dari Pusat Persetujuan (dipanggil listener) -----------------------------------------

    public function sinkronKeputusan(ApprovalRequest $approval, Keputusan $keputusan): void
    {
        $this->sinkron($approval, StatusDokumenStok::MenungguPersetujuan, function (StockDocument $dok, ?int $userId, ?string $catatan) use ($keputusan) {
            if ($keputusan === Keputusan::Kembalikan) {
                $this->keDraft($dok, AksiDokumenStok::Dikembalikan, $userId, $catatan);

                return;
            }
            if ($keputusan === Keputusan::Tolak) {
                $dok->forceFill(['status' => StatusDokumenStok::Ditolak])->save();
                $dok->logs()->create(['aksi' => AksiDokumenStok::Ditolak, 'user_id' => $userId, 'catatan' => $catatan]);

                return;
            }

            // Disetujui: pengurangan sudah dicadangkan sejak diajukan, jadi tidak bisa membuat saldo minus.
            $this->tulisLedger($dok, $userId);
            $dok->forceFill(['status' => StatusDokumenStok::Diposting, 'diposting_at' => now(), 'diposting_by' => $userId])->save();
            $dok->logs()->create(['aksi' => AksiDokumenStok::Disetujui, 'user_id' => $userId, 'catatan' => $catatan]);
            AuditLogService::record($userId, 'stock_document.approved', "{$dok->jenis->label()} {$dok->nomor} disetujui; stok diperbarui.", null, [
                'id' => $dok->id, 'baris' => $dok->items->count(),
            ]);
        });
    }

    public function sinkronPembatalan(ApprovalRequest $approval): void
    {
        $this->sinkron($approval, StatusDokumenStok::MenungguPersetujuan, fn (StockDocument $d, ?int $userId, ?string $catatan) => $this->keDraft($d, AksiDokumenStok::Ditarik, $userId, $catatan));
    }

    public function sinkronPengajuanUlang(ApprovalRequest $approval): void
    {
        $this->sinkron($approval, StatusDokumenStok::Draft, function (StockDocument $dok, ?int $userId, ?string $catatan) {
            $dok->forceFill(['status' => StatusDokumenStok::MenungguPersetujuan, 'diajukan_at' => now()])->save();
            $dok->logs()->create(['aksi' => AksiDokumenStok::Diajukan, 'user_id' => $userId, 'catatan' => $catatan]);
        });
    }

    // ---------------------------------------------------------------------------------------------

    /** @return list<string> */
    private static function jenisPersetujuan(): array
    {
        return array_values(array_map(fn (JenisTransaksiStok $j) => $j->value,
            array_filter(JenisTransaksiStok::cases(), fn (JenisTransaksiStok $j) => $j->jenisPersetujuan() !== null)));
    }

    public static function labelMutasi(string $jenis): string
    {
        return match ($jenis) {
            'penerimaan' => 'Penerimaan',
            'retur_pemasok' => 'Retur pemasok',
            'saldo_awal' => 'Saldo awal',
            'pengeluaran' => 'Pengeluaran',
            'transfer_keluar' => 'Transfer keluar',
            'transfer_masuk' => 'Transfer masuk',
            'opname' => 'Stok opname',
            'koreksi' => 'Koreksi stok',
            'pemusnahan' => 'Pemusnahan',
            default => ucfirst(str_replace('_', ' ', $jenis)),
        };
    }

    /** @param  callable(StockDocument, ?int, ?string): void  $ubah */
    private function sinkron(ApprovalRequest $approval, StatusDokumenStok $harus, callable $ubah): void
    {
        if (! in_array($approval->jenis_dokumen, [JenisDokumen::PenyesuaianStok, JenisDokumen::PemusnahanObat], true)) {
            return;
        }
        DB::transaction(function () use ($approval, $harus, $ubah) {
            $dok = StockDocument::query()->with('items')->where('approval_request_id', $approval->id)->lockForUpdate()->first();
            if ($dok === null || $dok->status !== $harus) {
                return;
            }
            $log = $approval->logs()->reorder('id', 'desc')->first();
            $ubah($dok, $log?->user_id, $log?->catatan);
        });
    }

    private function keDraft(StockDocument $dok, AksiDokumenStok $aksi, ?int $userId, ?string $catatan): void
    {
        $dok->forceFill(['status' => StatusDokumenStok::Draft])->save();
        $dok->logs()->create(['aksi' => $aksi, 'user_id' => $userId, 'catatan' => $catatan]);
    }

    private function kunciDraft(StockDocument $dok, string $aksi): StockDocument
    {
        $dok = StockDocument::query()->with('approval')->lockForUpdate()->findOrFail($dok->id);
        if ($dok->status !== StatusDokumenStok::Draft) {
            throw ValidationException::withMessages(['status' => "Hanya draft yang dapat {$aksi} (status saat ini: {$dok->status->label()})."]);
        }

        return $dok;
    }

    /**
     * Header dokumen: nama gudang resmi dan gudang tujuan transfer.
     *
     * @param  array<string, mixed>  $data
     * @return array{area: string, gudang: string, gudang_tujuan: ?string}
     */
    private function header(JenisTransaksiStok $jenis, array $data): array
    {
        $gudang = Warehouse::namaKanonik((string) $data['gudang']);
        $tujuan = null;
        if ($jenis === JenisTransaksiStok::Transfer) {
            $tujuan = Warehouse::namaKanonik((string) ($data['gudang_tujuan'] ?? ''));
            if ($tujuan === '' || mb_strtolower($tujuan) === mb_strtolower($gudang)) {
                throw ValidationException::withMessages(['gudangTujuan' => 'Gudang tujuan wajib diisi dan berbeda dari gudang asal.']);
            }
        }

        return ['area' => (string) $data['area'], 'gudang' => $gudang, 'gudang_tujuan' => $tujuan];
    }

    /** Kunci baris stock_lots semua lot yang disentuh (urut kunci agar tidak saling mengunci). */
    private function kunciLot(StockDocument $dok): void
    {
        $kunci = [];
        foreach ($dok->items as $i) {
            foreach (array_filter([$dok->gudang, $dok->gudang_tujuan]) as $g) {
                $kunci[$g."\0".$i->drug_product_id."\0".$i->satuan."\0".$i->nomor_batch] = ['gudang' => $g, 'produkId' => (int) $i->drug_product_id, 'satuan' => $i->satuan, 'nomorBatch' => $i->nomor_batch];
            }
        }
        ksort($kunci);
        foreach ($kunci as $k) {
            $this->saldo->lotTerkunci($k);
        }
    }

    /**
     * Validasi baris dokumen dan lengkapi data lot. Lot diambil dari buku stok gudang (kecuali saldo awal: produk +
     * batch baru). Jumlah dicek terhadap stok tersedia. Opname: stok sistem = saldo saat ini (yang tercatat saat diajukan
     * menjadi snapshot yang dipakai saat disetujui).
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function siapkan(JenisTransaksiStok $jenis, string $area, string $gudang, ?string $tujuan, array $items): array
    {
        $kelas = self::kelasArea($area);
        $produk = DrugProduct::query()->with(['packagings' => fn ($q) => $q->where('is_active', true)])
            ->whereIn('id', array_map(fn ($i) => (int) $i['drug_product_id'], $items))->get()->keyBy('id');
        $hasil = [];
        $dipakai = [];
        $hariIni = today();

        foreach (array_values($items) as $n => $item) {
            $galat = fn (string $kolom, string $pesan) => ValidationException::withMessages(["items.{$n}.{$kolom}" => $pesan]);
            $p = $produk->get((int) $item['drug_product_id']);
            if ($p === null) {
                throw $galat('produkId', 'Produk tidak ditemukan.');
            }
            if (! in_array($p->kelas, $kelas, true)) {
                throw $galat('produkId', "{$p->name} bukan kelas ".implode('/', $kelas).'.');
            }
            $batch = trim((string) $item['nomor_batch']);
            $satuan = trim((string) $item['satuan']);
            $kunciLot = $p->id."\0".mb_strtolower($satuan)."\0".$batch;
            if (isset($dipakai[$kunciLot])) {
                throw $galat('nomorBatch', "Lot {$p->name} batch {$batch} sudah ada di dokumen ini.");
            }
            $dipakai[$kunciLot] = true;
            $alasan = isset($item['alasan']) && trim((string) $item['alasan']) !== '' ? trim((string) $item['alasan']) : null;
            if ($jenis->wajibAlasan() && $alasan === null) {
                throw $galat('alasan', 'Alasan wajib diisi.');
            }
            $jumlah = (int) ($item['jumlah'] ?? 0);

            if ($jenis === JenisTransaksiStok::SaldoAwal) {
                if (! $p->is_active) {
                    throw $galat('produkId', "{$p->name} sudah diarsipkan.");
                }
                $resmi = collect($this->mapping->satuanProduk($p))->first(fn ($s) => mb_strtolower($s) === mb_strtolower($satuan));
                if ($resmi === null) {
                    throw $galat('satuan', "Satuan {$satuan} tidak terdaftar untuk {$p->name}.");
                }
                if (empty($item['tanggal_kedaluwarsa'])) {
                    throw $galat('tanggalKedaluwarsa', 'Tanggal kedaluwarsa wajib diisi.');
                }
                if ($jumlah < 1) {
                    throw $galat('jumlah', 'Jumlah minimal 1.');
                }
                if (StockLedger::query()->where('gudang', $gudang)->where('drug_product_id', $p->id)->where('satuan', $resmi)->where('nomor_batch', $batch)->exists()) {
                    throw $galat('nomorBatch', "Lot {$batch} sudah tercatat di {$gudang}. Gunakan koreksi stok atau opname.");
                }
                $hasil[] = [
                    'drug_product_id' => $p->id, 'satuan' => $resmi, 'nomor_batch' => $batch,
                    'tanggal_kedaluwarsa' => $item['tanggal_kedaluwarsa'], 'jumlah' => $jumlah, 'stok_fisik' => null, 'stok_sistem' => null,
                    'harga_satuan' => $item['harga_satuan'] ?? null, 'alasan' => $alasan,
                ];

                continue;
            }

            $ledger = StockLedger::query()->where('gudang', $gudang)->where('drug_product_id', $p->id)->where('satuan', $satuan)->where('nomor_batch', $batch);
            if (! (clone $ledger)->exists()) {
                throw $galat('nomorBatch', "Lot {$p->name} batch {$batch} ({$satuan}) tidak ada di {$gudang}.");
            }
            $kedaluwarsa = (clone $ledger)->max('tanggal_kedaluwarsa');
            $saldo = $this->stok->saldo($gudang, $p->id, $satuan, $batch);
            $tersedia = $this->stok->tersedia($gudang, $p->id, $satuan, $batch);
            $infoTersedia = "stok tersedia {$tersedia} {$satuan}";

            if ($jenis->wajibLotLayak()) {
                $blokir = StockLot::query()->where('gudang', $gudang)->where('drug_product_id', $p->id)->where('satuan', $satuan)->where('nomor_batch', $batch)->where('is_blocked', true)->exists();
                if ($blokir) {
                    throw $galat('nomorBatch', "Lot {$batch} sedang diblokir.");
                }
                if ($kedaluwarsa !== null && Carbon::parse($kedaluwarsa)->lt($hariIni)) {
                    throw $galat('nomorBatch', "Lot {$batch} sudah kedaluwarsa. Gunakan pemusnahan.");
                }
            }

            $stokFisik = null;
            $stokSistem = null;
            if ($jenis === JenisTransaksiStok::Opname) {
                if (! isset($item['stok_fisik']) || (int) $item['stok_fisik'] < 0) {
                    throw $galat('stokFisik', 'Stok fisik wajib diisi (minimal 0).');
                }
                $stokFisik = (int) $item['stok_fisik'];
                $stokSistem = $saldo;
                $jumlah = $stokFisik - $saldo;
                if ($jumlah < 0 && -$jumlah > $tersedia) {
                    throw $galat('stokFisik', 'Selisih kurang '.(-$jumlah)." melebihi {$infoTersedia} (sebagian dicadangkan retur/reservasi/dokumen lain).");
                }
            } elseif ($jenis === JenisTransaksiStok::Koreksi) {
                if ($jumlah === 0) {
                    throw $galat('jumlah', 'Jumlah koreksi tidak boleh 0 (+ menambah, - mengurangi).');
                }
                if ($jumlah < 0 && -$jumlah > $tersedia) {
                    throw $galat('jumlah', "Pengurangan melebihi {$infoTersedia}.");
                }
            } else {
                if ($jumlah < 1) {
                    throw $galat('jumlah', 'Jumlah minimal 1.');
                }
                if ($jumlah > $tersedia) {
                    throw $galat('jumlah', "Melebihi {$infoTersedia}.");
                }
            }

            $hasil[] = [
                'drug_product_id' => $p->id, 'satuan' => $satuan, 'nomor_batch' => $batch,
                'tanggal_kedaluwarsa' => $kedaluwarsa ? substr((string) $kedaluwarsa, 0, 10) : null,
                'jumlah' => $jumlah, 'stok_fisik' => $stokFisik, 'stok_sistem' => $stokSistem,
                'harga_satuan' => null, 'alasan' => $alasan,
            ];
        }
        if (count($hasil) > self::MAKS_ITEM) {
            throw ValidationException::withMessages(['items' => 'Maksimal '.self::MAKS_ITEM.' baris per dokumen.']);
        }

        return $hasil;
    }

    /** Tulis mutasi stock_ledger untuk semua baris dokumen. */
    private function tulisLedger(StockDocument $dok, ?int $userId): void
    {
        $dok->loadMissing('items');
        foreach ($dok->items as $item) {
            $baris = fn (string $gudang, int $jumlah, string $jenis) => StockLedger::create([
                'gudang' => $gudang,
                'drug_product_id' => $item->drug_product_id,
                'satuan' => $item->satuan,
                'nomor_batch' => $item->nomor_batch,
                'tanggal_kedaluwarsa' => $item->tanggal_kedaluwarsa,
                'jumlah' => $jumlah,
                'jenis' => $jenis,
                'sumber_type' => 'stock_document_item',
                'sumber_id' => $item->id,
                'user_id' => $userId,
            ]);

            match ($dok->jenis) {
                JenisTransaksiStok::SaldoAwal => $baris($dok->gudang, $item->jumlah, 'saldo_awal'),
                JenisTransaksiStok::Pengeluaran => $baris($dok->gudang, -$item->jumlah, 'pengeluaran'),
                JenisTransaksiStok::Transfer => [$baris($dok->gudang, -$item->jumlah, 'transfer_keluar'), $baris((string) $dok->gudang_tujuan, $item->jumlah, 'transfer_masuk')],
                JenisTransaksiStok::Opname => $item->jumlah !== 0 ? $baris($dok->gudang, $item->jumlah, 'opname') : null,
                JenisTransaksiStok::Koreksi => $baris($dok->gudang, $item->jumlah, 'koreksi'),
                JenisTransaksiStok::Pemusnahan => $baris($dok->gudang, -$item->jumlah, 'pemusnahan'),
            };
        }
    }

    /** @return array{nomorDokumen: string, judul: string, ringkasan: string, unitPengaju: string, tautan: string} */
    private function isiPengajuan(StockDocument $dok): array
    {
        $daftar = $dok->items->map(function (StockDocumentItem $i) use ($dok) {
            $nama = $i->product?->name ?? 'Produk';
            $isi = match ($dok->jenis) {
                JenisTransaksiStok::Opname => "sistem {$i->stok_sistem}, fisik {$i->stok_fisik} (".($i->jumlah >= 0 ? '+' : '')."{$i->jumlah})",
                JenisTransaksiStok::Koreksi => ($i->jumlah >= 0 ? '+' : '')."{$i->jumlah}",
                default => (string) $i->jumlah,
            };

            return "{$nama} batch {$i->nomor_batch}: {$isi} {$i->satuan}".($i->alasan ? " ({$i->alasan})" : '');
        })->implode('; ');

        return [
            'nomorDokumen' => $dok->nomor,
            'judul' => mb_substr("{$dok->jenis->label()} {$dok->gudang} ({$dok->items->count()} lot)", 0, 200),
            'ringkasan' => mb_substr("{$dok->items->count()} lot di gudang {$dok->gudang}. {$daftar}.".($dok->catatan ? " Catatan: {$dok->catatan}" : ''), 0, 2000),
            'unitPengaju' => mb_substr($dok->gudang, 0, 120),
            'tautan' => '/persediaan-persetujuan-opname?nomor='.rawurlencode($dok->nomor),
        ];
    }
}
