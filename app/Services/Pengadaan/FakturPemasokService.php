<?php

namespace App\Services\Pengadaan;

use App\Enums\Pengadaan\AksiFaktur;
use App\Enums\Pengadaan\StatusFaktur;
use App\Enums\Pengadaan\StatusPenerimaan;
use App\Enums\Pengadaan\StatusRetur;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierPayment;
use App\Models\SupplierReturnItem;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Sequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Faktur Pemasok (tagihan atas barang yang sudah diterima). Alur status:
 *   draft --posting--> belum_dibayar --pembayaran disetujui--> dibayar_sebagian --> lunas
 * Pembayaran hanya lewat modul Pembayaran (PembayaranPemasokService), yang memanggil terapkanPembayaran() saat disetujui.
 *   draft --hapus--> (hilang);  belum_dibayar tanpa pembayaran --batalkan (wajib alasan)--> dibatalkan
 * Faktur selalu dari satu penerimaan (GR) yang sudah diposting. Batas tagih per baris GR:
 *   jumlah <= diterima - retur (menunggu/disetujui) - faktur diposting lain untuk baris yang sama.
 * Draft tidak memakai jatah; batas dihitung ulang saat posting di dalam kunci baris GR, karena beberapa
 * draft untuk GR yang sama bisa ada bersamaan. Nominal dihitung dalam sen (integer) agar bebas galat float.
 * Stok dan PO tidak diubah: faktur hanya mencatat utang ke pemasok.
 */
final class FakturPemasokService
{
    public const MAKS_ITEM = 100;

    /** Relasi yang dibutuhkan FakturResource. */
    public const RELASI = [
        'items.product:id,kode_lokal,name', 'payments.user:id,name', 'payments.pembayaran:id,nomor', 'logs.user:id,name', 'alokasiDiproses',
        'penerimaan:id,nomor,purchase_order_id', 'penerimaan.pesanan:id,nomor', 'supplier:id,kode,nama', 'pembuat:id,name',
    ];

    /** @param  array{search: ?string, status: ?string, nomor: ?string}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return SupplierInvoice::query()
            ->with(self::RELASI)
            ->when($f['nomor'], fn ($q, $n) => $q->where('nomor', $n))
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, int|float> jumlah per status + total, sisa utang, dan faktur lewat jatuh tempo */
    public function ringkasan(): array
    {
        $per = SupplierInvoice::query()->selectRaw('status, COUNT(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');
        $hasil = ['total' => (int) $per->sum()];
        foreach (StatusFaktur::cases() as $s) {
            $hasil[$s->value] = (int) ($per[$s->value] ?? 0);
        }

        $terbuka = SupplierInvoice::query()->whereIn('status', [StatusFaktur::BelumDibayar->value, StatusFaktur::DibayarSebagian->value]);
        $hasil['sisaUtang'] = round((float) (clone $terbuka)->sum(DB::raw('total - dibayar')), 2);
        $hasil['lewatJatuhTempo'] = (clone $terbuka)->whereDate('jatuh_tempo', '<', today())->count();

        return $hasil;
    }

    /** @return array{grSiap: list<array<string, mixed>>} */
    public function opsi(): array
    {
        $grs = GoodsReceipt::query()->where('status', StatusPenerimaan::Diposting->value)
            ->with(['items.product:id,kode_lokal,name', 'supplier:id,kode,nama,tempo_hari', 'pesanan:id,nomor'])
            ->orderByDesc('diposting_at')->orderByDesc('id')->limit(100)->get();
        $terpakai = $this->terpakai($grs->flatMap->items->pluck('id')->all(), null);

        $siap = [];
        foreach ($grs as $gr) {
            $items = $gr->items->map(fn (GoodsReceiptItem $i) => [
                'id' => (string) $i->id,
                'produkId' => (string) $i->drug_product_id,
                'kodeProduk' => $i->product?->kode_lokal ?? '',
                'namaProduk' => $i->product?->name ?? '',
                'satuan' => $i->satuan,
                'nomorBatch' => $i->nomor_batch,
                'diterima' => $i->jumlah,
                'bisaDitagih' => max(0, $i->jumlah - ($terpakai[$i->id] ?? 0)),
                'hargaSatuan' => $i->harga_satuan === null ? null : (float) $i->harga_satuan,
            ])->filter(fn ($i) => $i['bisaDitagih'] > 0)->values()->all();
            if ($items === []) {
                continue;
            }
            $siap[] = [
                'id' => (string) $gr->id,
                'nomor' => $gr->nomor,
                'pesanan' => $gr->pesanan?->nomor,
                'pemasok' => [
                    'id' => (string) $gr->supplier_id, 'kode' => $gr->supplier?->kode ?? '', 'nama' => $gr->supplier?->nama ?? '',
                    'tempoHari' => (int) ($gr->supplier?->tempo_hari ?? 0),
                ],
                'gudang' => $gr->gudang,
                'tanggalTerima' => $gr->tanggal_terima?->format('Y-m-d'),
                'items' => $items,
            ];
        }

        return ['grSiap' => $siap];
    }

    /** @param  array<string, mixed>  $data  kolom header + items (lihat FakturRequest::kolom) */
    public function create(array $data, User $user, bool $posting): SupplierInvoice
    {
        $faktur = DB::transaction(function () use ($data, $user) {
            $gr = $this->kunciPenerimaan((int) $data['goods_receipt_id']);
            [$items, $nilai] = $this->siapkan($gr, $data);
            $this->periksaNomorFaktur($gr->supplier_id, $data['nomor_faktur'], null);
            $tanggal = now()->format('Ymd');

            $faktur = SupplierInvoice::create([
                ...$this->header($data),
                ...$nilai,
                'nomor' => sprintf('FKT-%s-%04d', $tanggal, Sequence::next('faktur_pemasok:'.$tanggal)),
                'goods_receipt_id' => $gr->id,
                'supplier_id' => $gr->supplier_id,
                'gudang' => $gr->gudang,
                'dibayar' => 0,
                'status' => StatusFaktur::Draft,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $faktur->items()->createMany($items);
            $faktur->logs()->create(['aksi' => AksiFaktur::Dibuat, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'supplier_invoice.create', "Faktur pemasok {$faktur->nomor} dibuat.", null, [
                'id' => $faktur->id, 'goods_receipt_id' => $gr->id,
            ]);

            return $faktur;
        });

        return $posting ? $this->posting($faktur, $user) : $faktur->refresh();
    }

    /** @param  array<string, mixed>  $data */
    public function update(SupplierInvoice $faktur, array $data, User $user): SupplierInvoice
    {
        return DB::transaction(function () use ($faktur, $data, $user) {
            $faktur = $this->kunciDraft($faktur, 'diubah');
            if ((int) $data['goods_receipt_id'] !== (int) $faktur->goods_receipt_id) {
                throw ValidationException::withMessages(['penerimaanId' => 'Penerimaan asal tidak dapat diganti. Hapus draft ini dan catat faktur baru.']);
            }
            $gr = $this->kunciPenerimaan($faktur->goods_receipt_id);
            [$items, $nilai] = $this->siapkan($gr, $data);
            $this->periksaNomorFaktur($gr->supplier_id, $data['nomor_faktur'], $faktur->id);

            $faktur->fill([...$this->header($data), ...$nilai, 'updated_by' => $user->id])->save();
            $faktur->items()->delete();
            $faktur->items()->createMany($items);
            $faktur->logs()->create(['aksi' => AksiFaktur::Diubah, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'supplier_invoice.update', "Draft faktur pemasok {$faktur->nomor} diubah.", null, ['id' => $faktur->id]);

            return $faktur->refresh();
        });
    }

    public function delete(SupplierInvoice $faktur, User $user): void
    {
        DB::transaction(function () use ($faktur, $user) {
            $faktur = $this->kunciDraft($faktur, 'dihapus');
            AuditLogService::record($user->id, 'supplier_invoice.delete', "Draft faktur pemasok {$faktur->nomor} dihapus.", null, [
                'id' => $faktur->id, 'nomor_faktur' => $faktur->nomor_faktur,
            ]);
            $faktur->delete();
        });
    }

    /** Posting draft: faktur menjadi utang (belum dibayar). Batas tagih dicek ulang di dalam kunci GR. */
    public function posting(SupplierInvoice $faktur, User $user): SupplierInvoice
    {
        return DB::transaction(function () use ($faktur, $user) {
            $faktur = $this->kunciDraft($faktur, 'diposting');
            $gr = $this->kunciPenerimaan($faktur->goods_receipt_id);
            $faktur->load('items');
            if ($faktur->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Draft tidak memiliki baris tagihan untuk diposting.']);
            }
            $this->periksaBatas($gr, $faktur->items->map(fn (SupplierInvoiceItem $i) => [
                'goods_receipt_item_id' => $i->goods_receipt_item_id, 'jumlah' => $i->jumlah,
            ])->all(), $faktur->id);
            $this->periksaNomorFaktur($faktur->supplier_id, $faktur->nomor_faktur, $faktur->id);

            $faktur->forceFill([
                'status' => StatusFaktur::BelumDibayar, 'diposting_at' => now(), 'diposting_by' => $user->id, 'updated_by' => $user->id,
            ])->save();
            $faktur->logs()->create(['aksi' => AksiFaktur::Diposting, 'user_id' => $user->id]);
            AuditLogService::record($user->id, 'supplier_invoice.post', "Faktur pemasok {$faktur->nomor} diposting.", null, [
                'id' => $faktur->id, 'total' => (string) $faktur->total,
            ]);

            return $faktur->refresh();
        });
    }

    /**
     * Terapkan alokasi pembayaran yang DISETUJUI ke faktur (dipanggil PembayaranPemasokService di dalam transaksi,
     * dengan baris faktur sudah dikunci). Tidak melempar error: keputusan persetujuan sudah final, jadi nominal
     * dibatasi ke sisa tagihan (seharusnya selalu cukup karena dicadangkan sejak diajukan).
     *
     * @return int nominal yang diterapkan (sen)
     */
    public function terapkanPembayaran(SupplierInvoice $faktur, SupplierPayment $pembayaran, int $jumlahSen, ?int $userId): int
    {
        $jumlah = $faktur->status->bisaDibayar() ? min($jumlahSen, $faktur->sisaSen()) : 0;
        if ($jumlah <= 0) {
            return 0;
        }
        $rp = fn (int $sen) => number_format($sen / 100, 2, '.', '');

        $faktur->payments()->create([
            'supplier_payment_id' => $pembayaran->id,
            'tanggal_bayar' => $pembayaran->tanggal_bayar,
            'jumlah' => $rp($jumlah),
            'metode' => $pembayaran->metode,
            'referensi' => $pembayaran->referensi,
            'catatan' => $pembayaran->nomor,
            'user_id' => $userId,
        ]);
        $dibayar = SupplierInvoice::sen($faktur->dibayar) + $jumlah;
        $lunas = $dibayar >= SupplierInvoice::sen($faktur->total);
        $faktur->forceFill([
            'dibayar' => $rp($dibayar),
            'status' => $lunas ? StatusFaktur::Lunas : StatusFaktur::DibayarSebagian,
            'updated_by' => $userId,
        ])->save();

        $ket = "{$pembayaran->nomor}: Rp ".number_format($jumlah / 100, 0, ',', '.').' via '.$pembayaran->metode->label();
        $faktur->logs()->create(['aksi' => AksiFaktur::Pembayaran, 'user_id' => $userId, 'catatan' => mb_substr($ket, 0, 500)]);
        if ($lunas) {
            $faktur->logs()->create(['aksi' => AksiFaktur::Lunas, 'user_id' => $userId]);
        }

        return $jumlah;
    }

    /** Hanya faktur diposting yang belum dibayar sama sekali (draft cukup dihapus). */
    public function batalkan(SupplierInvoice $faktur, User $user, string $alasan): SupplierInvoice
    {
        return DB::transaction(function () use ($faktur, $user, $alasan) {
            $faktur = SupplierInvoice::query()->lockForUpdate()->findOrFail($faktur->id);
            if ($faktur->status !== StatusFaktur::BelumDibayar || SupplierInvoice::sen($faktur->dibayar) > 0) {
                throw ValidationException::withMessages(['status' => "Hanya faktur Belum Dibayar tanpa pembayaran yang dapat dibatalkan (status saat ini: {$faktur->status->label()})."]);
            }
            $diproses = $faktur->alokasiDiproses()->with('pembayaran:id,nomor')->get();
            if ($diproses->isNotEmpty()) {
                throw ValidationException::withMessages(['status' => 'Faktur sedang dalam pengajuan pembayaran ('.$diproses->pluck('pembayaran.nomor')->implode(', ').'). Tarik pengajuan itu dulu.']);
            }
            $faktur->forceFill([
                'status' => StatusFaktur::Dibatalkan, 'dibatalkan_at' => now(), 'alasan_batal' => $alasan, 'updated_by' => $user->id,
            ])->save();
            $faktur->logs()->create(['aksi' => AksiFaktur::Dibatalkan, 'user_id' => $user->id, 'catatan' => $alasan]);
            AuditLogService::record($user->id, 'supplier_invoice.cancel', "Faktur pemasok {$faktur->nomor} dibatalkan.", null, ['id' => $faktur->id]);

            return $faktur->refresh();
        });
    }

    // ---------------------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $data */
    private function header(array $data): array
    {
        return collect($data)->only(['nomor_faktur', 'tanggal_faktur', 'jatuh_tempo', 'catatan'])->all();
    }

    /**
     * Validasi baris terhadap GR, lalu hitung nilai faktur.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: list<array<string, mixed>>, 1: array{subtotal: string, diskon: string, ppn: string, total: string}}
     */
    private function siapkan(GoodsReceipt $gr, array $data): array
    {
        $itemGr = $gr->items()->get()->keyBy('id');
        $items = [];
        $subtotal = 0;
        foreach ($data['items'] as $i => $item) {
            $baris = $itemGr[$item['goods_receipt_item_id']] ?? null;
            if ($baris === null) {
                throw ValidationException::withMessages(["items.{$i}.penerimaanItemId" => "Baris bukan bagian dari {$gr->nomor}."]);
            }
            if (isset($items[$baris->id])) {
                throw ValidationException::withMessages(["items.{$i}.penerimaanItemId" => 'Baris penerimaan yang sama dipilih lebih dari sekali.']);
            }
            $items[$baris->id] = [
                'goods_receipt_item_id' => $baris->id,
                'drug_product_id' => $baris->drug_product_id,
                'satuan' => $baris->satuan,
                'nomor_batch' => $baris->nomor_batch,
                'jumlah' => $item['jumlah'],
                'harga_satuan' => $item['harga_satuan'],
            ];
            $subtotal += SupplierInvoice::sen($item['harga_satuan']) * $item['jumlah'];
        }
        $this->periksaBatas($gr, array_values($items), null);

        $diskon = SupplierInvoice::sen($data['diskon']);
        $ppn = SupplierInvoice::sen($data['ppn']);
        if ($diskon > $subtotal) {
            throw ValidationException::withMessages(['diskon' => 'Diskon tidak boleh melebihi subtotal.']);
        }
        $total = $subtotal - $diskon + $ppn;
        if ($total <= 0) {
            throw ValidationException::withMessages(['items' => 'Total faktur harus lebih dari Rp 0.']);
        }
        $rp = fn (int $sen) => number_format($sen / 100, 2, '.', '');

        return [array_values($items), ['subtotal' => $rp($subtotal), 'diskon' => $rp($diskon), 'ppn' => $rp($ppn), 'total' => $rp($total)]];
    }

    /**
     * Jumlah per baris GR <= diterima - retur (menunggu/disetujui) - faktur diposting lain.
     *
     * @param  list<array{goods_receipt_item_id: int, jumlah: int}>  $items
     */
    private function periksaBatas(GoodsReceipt $gr, array $items, ?int $kecualiFakturId): void
    {
        $itemGr = $gr->items()->get()->keyBy('id');
        $terpakai = $this->terpakai(array_column($items, 'goods_receipt_item_id'), $kecualiFakturId);
        foreach ($items as $i => $item) {
            $baris = $itemGr[$item['goods_receipt_item_id']];
            $batas = max(0, $baris->jumlah - ($terpakai[$baris->id] ?? 0));
            if ($item['jumlah'] > $batas) {
                throw ValidationException::withMessages(["items.{$i}.jumlah" => "Melebihi jumlah yang bisa ditagih untuk batch {$baris->nomor_batch} ({$batas} {$baris->satuan})."]);
            }
        }
    }

    /**
     * Jumlah yang sudah dipakai per baris GR: retur menunggu/disetujui + faktur diposting (bukan draft/batal).
     *
     * @param  list<int>  $itemIds
     * @return array<int, int>
     */
    private function terpakai(array $itemIds, ?int $kecualiFakturId): array
    {
        if ($itemIds === []) {
            return [];
        }
        $retur = SupplierReturnItem::query()->whereIn('goods_receipt_item_id', $itemIds)
            ->whereHas('retur', fn ($q) => $q->whereIn('status', StatusRetur::memakaiJatah()))
            ->groupBy('goods_receipt_item_id')->selectRaw('goods_receipt_item_id, SUM(jumlah) as total')
            ->pluck('total', 'goods_receipt_item_id');
        $faktur = SupplierInvoiceItem::query()->whereIn('goods_receipt_item_id', $itemIds)
            ->whereHas('faktur', fn ($q) => $q->whereIn('status', StatusFaktur::berlaku())
                ->when($kecualiFakturId, fn ($q, $id) => $q->whereKeyNot($id)))
            ->groupBy('goods_receipt_item_id')->selectRaw('goods_receipt_item_id, SUM(jumlah) as total')
            ->pluck('total', 'goods_receipt_item_id');

        $hasil = [];
        foreach ($itemIds as $id) {
            $hasil[$id] = (int) ($retur[$id] ?? 0) + (int) ($faktur[$id] ?? 0);
        }

        return $hasil;
    }

    /** Nomor faktur dari pemasok unik per pemasok di antara faktur yang tidak dibatalkan. */
    private function periksaNomorFaktur(int $supplierId, string $nomorFaktur, ?int $kecualiId): void
    {
        $ada = SupplierInvoice::query()->where('supplier_id', $supplierId)
            ->whereRaw('LOWER(nomor_faktur) = ?', [mb_strtolower($nomorFaktur)])
            ->where('status', '!=', StatusFaktur::Dibatalkan->value)
            ->when($kecualiId, fn ($q, $id) => $q->whereKeyNot($id))
            ->value('nomor');
        if ($ada !== null) {
            throw ValidationException::withMessages(['nomorFaktur' => "Nomor faktur ini sudah dicatat untuk pemasok yang sama ({$ada})."]);
        }
    }

    private function kunciPenerimaan(int $id): GoodsReceipt
    {
        $gr = GoodsReceipt::query()->lockForUpdate()->find($id);
        if ($gr === null) {
            throw ValidationException::withMessages(['penerimaanId' => 'Penerimaan tidak ditemukan.']);
        }
        if ($gr->status !== StatusPenerimaan::Diposting) {
            throw ValidationException::withMessages(['penerimaanId' => "{$gr->nomor} berstatus {$gr->status->label()}: hanya penerimaan yang sudah diposting yang dapat ditagih."]);
        }

        return $gr;
    }

    private function kunciDraft(SupplierInvoice $faktur, string $aksi): SupplierInvoice
    {
        $faktur = SupplierInvoice::query()->lockForUpdate()->findOrFail($faktur->id);
        if ($faktur->status !== StatusFaktur::Draft) {
            throw ValidationException::withMessages(['status' => "Hanya draft yang dapat {$aksi} (status saat ini: {$faktur->status->label()})."]);
        }

        return $faktur;
    }
}
