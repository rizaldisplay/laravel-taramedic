<?php

namespace App\Services\Pengadaan;

use App\Actions\Approval\ApprovalRouting;
use App\Actions\Approval\CancelApprovalRequest;
use App\Actions\Approval\ResubmitApprovalRequest;
use App\Actions\Approval\SubmitApprovalRequest;
use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\JenisDokumen;
use App\Enums\Approval\Keputusan;
use App\Enums\Pengadaan\AksiPermintaan;
use App\Enums\Pengadaan\AksiPesanan;
use App\Enums\Pengadaan\StatusPermintaan;
use App\Enums\Pengadaan\StatusPesanan;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalRequest;
use App\Models\ProcurementRequest;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Sequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pesanan Pembelian (PO). Alur status:
 *   draft --ajukan--> diajukan --(Pusat Persetujuan, jenis purchase_order)--> disetujui | ditolak
 *   diajukan --tarik / dikembalikan--> draft
 *   disetujui | diterima_sebagian --(posting Penerimaan Barang, PenerimaanBarangService)--> diterima_sebagian | diterima_penuh
 *   disetujui | diterima_sebagian --tutup (wajib alasan)--> ditutup
 * PO bisa dibuat dari Permintaan Pengadaan yang disetujui: permintaan menjadi dikonversi_po, dan kembali
 * disetujui bila draf PO dihapus atau PO ditolak. Nilai uang dihitung server dalam sen (tanpa float).
 * Status PO yang sudah diajukan hanya diubah listener SinkronPesananPembelian (event approval).
 */
final class PesananPembelianService
{
    public const MAKS_ITEM = 100;

    public function __construct(
        private readonly MappingProdukPemasokService $mapping,
        private readonly ItemProdukPengadaan $item,
    ) {}

    /** @param  array{search: ?string, status: ?string, pemasokId: ?int, nomor: ?string}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return PurchaseOrder::query()
            ->with(['items.product:id,kode_lokal,name', 'logs.user:id,name', 'supplier:id,kode,nama,tempo_hari', 'pembuat:id,name',
                'approval:id,nomor,status,tahap_aktif', 'permintaan:id,nomor', 'penerimaanDiposting.items.product:id,name'])
            ->when($f['nomor'], fn ($q, $n) => $q->where('nomor', $n))
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($f['pemasokId'], fn ($q, $id) => $q->where('supplier_id', $id))
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, int> jumlah per status + total */
    public function ringkasan(): array
    {
        $per = PurchaseOrder::query()->selectRaw('status, COUNT(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');
        $hasil = ['total' => (int) $per->sum()];
        foreach (StatusPesanan::cases() as $s) {
            $hasil[$s->value] = (int) ($per[$s->value] ?? 0);
        }

        return $hasil;
    }

    public function opsi(): array
    {
        try {
            app(ApprovalRouting::class)->versionFor(JenisDokumen::PurchaseOrder);
            $alurAktif = true;
        } catch (ApprovalException) {
            $alurAktif = false;
        }

        $gudang = PurchaseOrder::query()->select('gudang')->distinct()->pluck('gudang')
            ->merge(ProcurementRequest::query()->select('gudang')->distinct()->pluck('gudang'))
            ->unique()->sort()->values()->take(30)->all();

        return [
            'status' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label()], StatusPesanan::cases()),
            'pemasok' => Supplier::query()->where('is_active', true)->orderBy('nama')->get(['id', 'kode', 'nama', 'tempo_hari'])
                ->map(fn ($s) => ['id' => (string) $s->id, 'kode' => $s->kode, 'nama' => $s->nama, 'tempoHari' => $s->tempo_hari])->all(),
            'gudang' => $gudang,
            'permintaanSiap' => $this->permintaanSiap(),
            'alurPersetujuanAktif' => $alurAktif,
        ];
    }

    /**
     * Produk aktif + satuan; bila pemasok dipilih, sertakan harga beli mapping aktifnya per satuan.
     *
     * @return list<array{id: string, kode: string, nama: string, kelas: string, satuan: list<string>, harga: array<string, float>}>
     */
    public function produk(?string $search, ?int $pemasokId): array
    {
        $produk = $this->mapping->produkOpsi($search);

        return $this->denganHarga($produk, $pemasokId);
    }

    /** @param  array<string, mixed>  $data  kolom header + items[{drug_product_id, satuan, harga_satuan, jumlah_dipesan}] */
    public function create(array $data, User $user, bool $ajukan): PurchaseOrder
    {
        $po = DB::transaction(function () use ($data, $user) {
            $this->periksaPemasok($data['supplier_id']);
            $items = $this->item->baku($data['items']);
            $nilai = $this->hitung($items, $data['diskon'], $data['ppn']);
            $permintaan = isset($data['procurement_request_id']) ? $this->kunciPermintaanSiap((int) $data['procurement_request_id']) : null;
            $tanggal = now()->format('Ymd');

            $po = PurchaseOrder::create([
                ...collect($data)->except(['items', 'diskon', 'ppn'])->all(),
                ...$nilai,
                'nomor' => sprintf('PO-%s-%04d', $tanggal, Sequence::next('pesanan_pembelian:'.$tanggal)),
                'status' => StatusPesanan::Draft,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $po->items()->createMany($items);
            $po->logs()->create(['aksi' => AksiPesanan::Dibuat, 'user_id' => $user->id, 'catatan' => $permintaan ? "Dari permintaan {$permintaan->nomor}" : null]);

            if ($permintaan) {
                $permintaan->forceFill(['status' => StatusPermintaan::DikonversiPo])->save();
                $permintaan->logs()->create(['aksi' => AksiPermintaan::JadiPo, 'user_id' => $user->id, 'catatan' => $po->nomor]);
            }
            AuditLogService::record($user->id, 'purchase_order.create', "Pesanan pembelian {$po->nomor} dibuat.", null, [
                'id' => $po->id, 'procurement_request_id' => $permintaan?->id,
            ]);

            return $po;
        });

        return $ajukan ? $this->ajukan($po, $user, null) : $po;
    }

    /** @param  array<string, mixed>  $data */
    public function update(PurchaseOrder $po, array $data, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $data, $user) {
            $po = $this->kunciDraf($po, 'diubah');
            $this->periksaPemasok($data['supplier_id']);
            $items = $this->item->baku($data['items']);
            $nilai = $this->hitung($items, $data['diskon'], $data['ppn']);

            // Asal permintaan tidak bisa diganti setelah PO dibuat.
            $po->fill([...collect($data)->except(['items', 'diskon', 'ppn', 'procurement_request_id'])->all(), ...$nilai, 'updated_by' => $user->id])->save();
            $po->items()->delete();
            $po->items()->createMany($items);
            $po->logs()->create(['aksi' => AksiPesanan::Diubah, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'purchase_order.update', "Pesanan pembelian {$po->nomor} diubah.", null, ['id' => $po->id]);

            return $po;
        });
    }

    public function delete(PurchaseOrder $po, User $user): void
    {
        DB::transaction(function () use ($po, $user) {
            $po = $this->kunciDraf($po, 'dihapus');
            if ($po->approval?->status === ApprovalStatus::Dikembalikan) {
                app(CancelApprovalRequest::class)->handle($po->approval, $user, 'Draf PO dihapus pengaju.');
            }
            $this->lepasPermintaan($po, $user->id);
            AuditLogService::record($user->id, 'purchase_order.delete', "Pesanan pembelian {$po->nomor} dihapus.", null, ['id' => $po->id, 'nomor' => $po->nomor]);
            $po->delete();
        });
    }

    /** Ajukan draf ke Pusat Persetujuan (atau ajukan ulang pengajuan yang dikembalikan). */
    public function ajukan(PurchaseOrder $po, User $user, ?string $catatan): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $user, $catatan) {
            $po = $this->kunciDraf($po, 'diajukan');
            $po->load(['items.product:id,name', 'approval', 'supplier']);
            if ($po->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Tambahkan minimal satu item sebelum mengajukan.']);
            }
            if (! $po->supplier?->is_active) {
                throw ValidationException::withMessages(['pemasokId' => 'Pemasok sedang diarsipkan. Ganti pemasok sebelum mengajukan.']);
            }
            $isi = $this->isiPengajuan($po);

            if ($po->approval?->status === ApprovalStatus::Dikembalikan && $po->approval->pengaju_id === $user->id) {
                $po->approval->update(['judul' => $isi['judul'], 'ringkasan' => $isi['ringkasan'], 'unit_pengaju' => $isi['unitPengaju']]);
                // Status PO diselaraskan listener (event ApprovalRequestResubmitted).
                app(ResubmitApprovalRequest::class)->handle($po->approval, $user, $catatan);
            } else {
                $approval = app(SubmitApprovalRequest::class)->handle(JenisDokumen::PurchaseOrder, $user, $isi, $po);
                if ($catatan !== null) {
                    $approval->logs()->reorder('id', 'desc')->first()?->update(['catatan' => $catatan]);
                }
                $po->forceFill([
                    'status' => StatusPesanan::Diajukan, 'approval_request_id' => $approval->id,
                    'diajukan_at' => now(), 'diputuskan_at' => null, 'updated_by' => $user->id,
                ])->save();
                $po->logs()->create(['aksi' => AksiPesanan::Diajukan, 'user_id' => $user->id, 'catatan' => $catatan]);
            }
            AuditLogService::record($user->id, 'purchase_order.submit', "Pesanan pembelian {$po->nomor} diajukan.", null, ['id' => $po->id]);

            return $po->refresh();
        });
    }

    /** Tarik pengajuan yang masih menunggu persetujuan; PO kembali menjadi draf. */
    public function tarik(PurchaseOrder $po, User $user, ?string $catatan): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $user, $catatan) {
            $po = PurchaseOrder::query()->with('approval')->lockForUpdate()->findOrFail($po->id);
            if ($po->status !== StatusPesanan::Diajukan) {
                throw ValidationException::withMessages(['status' => "PO berstatus {$po->status->label()} tidak dapat ditarik."]);
            }
            if ($po->approval && ! $po->approval->status->isFinal()) {
                app(CancelApprovalRequest::class)->handle($po->approval, $user, $catatan);
            } else {
                $this->keDraf($po, AksiPesanan::Ditarik, $user->id, $catatan);
            }
            AuditLogService::record($user->id, 'purchase_order.withdraw', "Pengajuan PO {$po->nomor} ditarik.", null, ['id' => $po->id]);

            return $po->refresh();
        });
    }

    /** Tutup PO yang disetujui / diterima sebagian: sisa barang tidak akan diterima lagi. */
    public function tutup(PurchaseOrder $po, User $user, string $alasan): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $user, $alasan) {
            $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($po->id);
            if (! $po->status->bisaDitutup()) {
                throw ValidationException::withMessages(['status' => "PO berstatus {$po->status->label()} tidak dapat ditutup."]);
            }
            $po->forceFill(['status' => StatusPesanan::Ditutup, 'ditutup_at' => now(), 'alasan_tutup' => $alasan, 'updated_by' => $user->id])->save();
            $po->logs()->create(['aksi' => AksiPesanan::Ditutup, 'user_id' => $user->id, 'catatan' => $alasan]);
            AuditLogService::record($user->id, 'purchase_order.close', "Pesanan pembelian {$po->nomor} ditutup.", null, ['id' => $po->id]);

            return $po->refresh();
        });
    }

    // --- Sinkron dari Pusat Persetujuan (dipanggil listener) -----------------------------------------

    public function sinkronKeputusan(ApprovalRequest $approval, Keputusan $keputusan): void
    {
        $this->sinkron($approval, StatusPesanan::Diajukan, function (PurchaseOrder $po, ?int $userId, ?string $catatan) use ($keputusan) {
            if ($keputusan === Keputusan::Kembalikan) {
                $this->keDraf($po, AksiPesanan::Dikembalikan, $userId, $catatan);

                return;
            }
            $setuju = $keputusan === Keputusan::Setuju;
            $po->forceFill(['status' => $setuju ? StatusPesanan::Disetujui : StatusPesanan::Ditolak, 'diputuskan_at' => now()])->save();
            $po->logs()->create(['aksi' => $setuju ? AksiPesanan::Disetujui : AksiPesanan::Ditolak, 'user_id' => $userId, 'catatan' => $catatan]);
            if (! $setuju) {
                $this->lepasPermintaan($po, $userId);
            }
        });
    }

    public function sinkronPembatalan(ApprovalRequest $approval): void
    {
        $this->sinkron($approval, StatusPesanan::Diajukan, fn (PurchaseOrder $po, ?int $userId, ?string $catatan) => $this->keDraf($po, AksiPesanan::Ditarik, $userId, $catatan));
    }

    public function sinkronPengajuanUlang(ApprovalRequest $approval): void
    {
        $this->sinkron($approval, StatusPesanan::Draft, function (PurchaseOrder $po, ?int $userId, ?string $catatan) {
            $po->forceFill(['status' => StatusPesanan::Diajukan, 'diajukan_at' => now()])->save();
            $po->logs()->create(['aksi' => AksiPesanan::Diajukan, 'user_id' => $userId, 'catatan' => $catatan]);
        });
    }

    // ---------------------------------------------------------------------------------------------

    /** @param  callable(PurchaseOrder, ?int, ?string): void  $ubah */
    private function sinkron(ApprovalRequest $approval, StatusPesanan $harus, callable $ubah): void
    {
        if ($approval->jenis_dokumen !== JenisDokumen::PurchaseOrder) {
            return;
        }
        DB::transaction(function () use ($approval, $harus, $ubah) {
            $po = PurchaseOrder::query()->where('approval_request_id', $approval->id)->lockForUpdate()->first();
            if ($po === null || $po->status !== $harus) {
                return;
            }
            $log = $approval->logs()->reorder('id', 'desc')->first();
            $ubah($po, $log?->user_id, $log?->catatan);
        });
    }

    private function keDraf(PurchaseOrder $po, AksiPesanan $aksi, ?int $userId, ?string $catatan): void
    {
        $po->forceFill(['status' => StatusPesanan::Draft, 'diputuskan_at' => null])->save();
        $po->logs()->create(['aksi' => $aksi, 'user_id' => $userId, 'catatan' => $catatan]);
    }

    private function kunciDraf(PurchaseOrder $po, string $aksi): PurchaseOrder
    {
        $po = PurchaseOrder::query()->with('approval')->lockForUpdate()->findOrFail($po->id);
        if ($po->status !== StatusPesanan::Draft) {
            throw ValidationException::withMessages(['status' => "Hanya draf yang dapat {$aksi} (status saat ini: {$po->status->label()})."]);
        }

        return $po;
    }

    private function kunciPermintaanSiap(int $id): ProcurementRequest
    {
        $pr = ProcurementRequest::query()->lockForUpdate()->find($id);
        if ($pr === null || $pr->status !== StatusPermintaan::Disetujui) {
            throw ValidationException::withMessages(['permintaanId' => 'Hanya permintaan pengadaan berstatus Disetujui yang dapat dibuatkan PO.']);
        }

        return $pr;
    }

    /** Permintaan kembali bisa dibuatkan PO bila tidak ada PO lain (selain yang ditolak) yang memakainya. */
    private function lepasPermintaan(PurchaseOrder $po, ?int $userId): void
    {
        if ($po->procurement_request_id === null) {
            return;
        }
        $pr = ProcurementRequest::query()->lockForUpdate()->find($po->procurement_request_id);
        $masihDipakai = PurchaseOrder::query()->where('procurement_request_id', $po->procurement_request_id)->whereKeyNot($po->id)
            ->where('status', '!=', StatusPesanan::Ditolak->value)->exists();
        if ($pr === null || $pr->status !== StatusPermintaan::DikonversiPo || $masihDipakai) {
            return;
        }
        $pr->forceFill(['status' => StatusPermintaan::Disetujui])->save();
        $pr->logs()->create(['aksi' => AksiPermintaan::PoBatal, 'user_id' => $userId, 'catatan' => $po->nomor]);
    }

    private function periksaPemasok(int $id): void
    {
        if (! Supplier::query()->whereKey($id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['pemasokId' => 'Pemasok tidak ditemukan atau sedang diarsipkan.']);
        }
    }

    /**
     * Hitung dalam sen agar bebas galat pembulatan float.
     *
     * @param  list<array{harga_satuan: string|float, jumlah_dipesan: int}>  $items
     * @return array{subtotal: string, diskon: string, ppn: string, total: string}
     */
    private function hitung(array $items, string|float|int $diskon, string|float|int $ppn): array
    {
        $sen = fn ($v) => (int) round(((float) $v) * 100);
        $subtotal = array_sum(array_map(fn ($i) => $sen($i['harga_satuan']) * (int) $i['jumlah_dipesan'], $items));
        $d = $sen($diskon);
        $p = $sen($ppn);
        if ($d > $subtotal) {
            throw ValidationException::withMessages(['diskon' => 'Diskon tidak boleh melebihi subtotal.']);
        }
        $total = $subtotal - $d + $p;
        if ($total > 999999999999999) {
            throw ValidationException::withMessages(['items' => 'Total PO terlalu besar.']);
        }
        $rp = fn (int $v) => number_format($v / 100, 2, '.', '');

        return ['subtotal' => $rp($subtotal), 'diskon' => $rp($d), 'ppn' => $rp($p), 'total' => $rp($total)];
    }

    /** @return list<array<string, mixed>> */
    private function permintaanSiap(): array
    {
        $prs = ProcurementRequest::query()->where('status', StatusPermintaan::Disetujui->value)
            ->with(['items.product:id,kode_lokal,name,satuan_dasar', 'items.product.packagings'])
            ->orderByDesc('diputuskan_at')->limit(50)->get();

        return $prs->map(function (ProcurementRequest $pr) {
            $item = $pr->items->map(fn ($i) => [
                'produkId' => (string) $i->drug_product_id,
                'kodeProduk' => $i->product?->kode_lokal ?? '',
                'namaItem' => $i->product?->name ?? '',
                'satuan' => $i->satuan,
                'satuanOpsi' => $i->product ? $this->mapping->satuanProduk($i->product) : [$i->satuan],
                'jumlah' => $i->jumlah_diminta,
            ])->values()->all();

            return [
                'id' => (string) $pr->id,
                'nomor' => $pr->nomor,
                'gudang' => $pr->gudang,
                'dibutuhkanPada' => $pr->dibutuhkan_pada?->format('Y-m-d'),
                'pemasokId' => $pr->supplier_id ? (string) $pr->supplier_id : null,
                'items' => $item,
            ];
        })->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $produk
     * @return list<array<string, mixed>>
     */
    private function denganHarga(array $produk, ?int $pemasokId): array
    {
        $harga = $pemasokId === null ? collect() : SupplierProduct::query()->where('supplier_id', $pemasokId)->where('is_active', true)
            ->whereIn('drug_product_id', array_map(fn ($p) => (int) $p['id'], $produk))->get(['drug_product_id', 'satuan', 'harga_beli'])
            ->groupBy('drug_product_id');

        return array_map(fn ($p) => [...$p, 'harga' => (object) ($harga->get((int) $p['id'])?->mapWithKeys(
            fn ($m) => [$m->satuan => (float) $m->harga_beli])->all() ?? [])], $produk);
    }

    /** @return array{nomorDokumen: string, judul: string, ringkasan: string, unitPengaju: string, tautan: string} */
    private function isiPengajuan(PurchaseOrder $po): array
    {
        $daftar = $po->items->map(fn ($i) => ($i->product?->name ?? 'Produk').' '.$i->jumlah_dipesan.' '.$i->satuan)->implode(', ');
        $total = 'Rp '.number_format((float) $po->total, 0, ',', '.');
        $kapan = $po->tanggal_diharapkan ? ', diharapkan '.$po->tanggal_diharapkan->format('d/m/Y') : '';

        return [
            'nomorDokumen' => $po->nomor,
            'judul' => mb_substr("PO {$po->supplier->nama} senilai {$total}", 0, 200),
            'ringkasan' => mb_substr("{$po->items->count()} item ke gudang {$po->gudang}{$kapan}. Item: {$daftar}.", 0, 2000),
            'unitPengaju' => mb_substr($po->gudang, 0, 120),
            'tautan' => '/pesanan-pembelian?nomor='.rawurlencode($po->nomor),
        ];
    }
}
