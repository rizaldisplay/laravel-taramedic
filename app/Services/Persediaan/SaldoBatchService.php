<?php

namespace App\Services\Persediaan;

use App\Enums\Persediaan\KelayakanLot;
use App\Enums\Persediaan\StatusReservasi;
use App\Models\DrugProduct;
use App\Models\StockLedger;
use App\Models\StockLot;
use App\Models\StockReservation;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saldo lot = agregat stock_ledger per gudang + produk + satuan + batch (fisik = SUM jumlah).
 * Ditahan = cadangan retur pemasok menunggu persetujuan + reservasi aktif + dokumen stok menunggu persetujuan. Tersedia = fisik - ditahan,
 * atau 0 bila lot diblokir/kedaluwarsa. Keadaan blokir & reservasi disimpan di stock_lots / stock_reservations.
 */
final class SaldoBatchService
{
    public function __construct(private readonly StokService $stok) {}

    /**
     * @param  array{search: ?string, gudang: ?string, saldoNol: bool, kelas?: list<string>}  $f
     * @return array{0: LengthAwarePaginator, 1: list<array<string, mixed>>}
     */
    public function list(array $f, int $page, int $perPage): array
    {
        $q = DB::table('stock_ledger as l')
            ->join('drug_products as p', 'p.id', '=', 'l.drug_product_id')
            ->selectRaw('l.gudang, l.drug_product_id, l.satuan, l.nomor_batch, SUM(l.jumlah) as fisik, MAX(l.tanggal_kedaluwarsa) as kedaluwarsa')
            ->groupBy('l.gudang', 'l.drug_product_id', 'l.satuan', 'l.nomor_batch')
            ->when($f['gudang'], fn ($q, $g) => $q->where('l.gudang', $g))
            ->when($f['kelas'] ?? null, fn ($q, $k) => $q->whereIn('p.kelas', $k))
            ->when($f['search'], function ($q, $s) {
                $like = '%'.addcslashes(mb_strtolower($s), '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(p.name) LIKE ?', [$like])->orWhereRaw('LOWER(p.kode_lokal) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(l.nomor_batch) LIKE ?', [$like])->orWhereRaw('LOWER(l.gudang) LIKE ?', [$like]));
            })
            ->when(! $f['saldoNol'], fn ($q) => $q->havingRaw('SUM(l.jumlah) <> 0'))
            // FEFO: kedaluwarsa terdekat lebih dulu, lot tanpa tanggal di akhir.
            ->orderByRaw('CASE WHEN MAX(l.tanggal_kedaluwarsa) IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('MAX(l.tanggal_kedaluwarsa)')
            ->orderBy('l.gudang')->orderBy('l.drug_product_id')->orderBy('l.satuan')->orderBy('l.nomor_batch');

        $p = $q->paginate($perPage, ['*'], 'page', $page);

        return [$p, $this->lengkapi(collect($p->items())->all())];
    }

    /** Nama gudang untuk filter (master, aktif dulu). @return list<string> */
    public function opsiGudang(): array
    {
        return Warehouse::query()->orderByDesc('is_active')->orderBy('nama')->pluck('nama')->all();
    }

    public function reservasi(int $page, int $perPage): LengthAwarePaginator
    {
        return StockReservation::query()
            ->with(['lot.product:id,name,kode_lokal', 'pembuat:id,name', 'pelepas:id,name'])
            ->orderByRaw("CASE WHEN status = 'aktif' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @param  array{gudang: string, produkId: int, satuan: string, nomorBatch: string}  $k */
    public function ubahBlokir(array $k, bool $blokir, string $alasan, ?int $userId): array
    {
        $this->pastikanAda($k);

        DB::transaction(function () use ($k, $blokir, $alasan, $userId) {
            $lot = $this->lotTerkunci($k);
            if ($lot->is_blocked === $blokir) {
                throw ValidationException::withMessages(['alasan' => $blokir ? 'Lot ini sudah diblokir.' : 'Lot ini tidak sedang diblokir.']);
            }
            $lot->update([
                'is_blocked' => $blokir,
                'alasan_blokir' => $alasan,
                'diblokir_at' => $blokir ? now() : null,
                'diblokir_by' => $blokir ? $userId : null,
                'updated_by' => $userId,
            ]);
        });

        $nama = DrugProduct::query()->whereKey($k['produkId'])->value('name') ?? 'Produk';
        AuditLogService::record($userId, $blokir ? 'stock_lot.block' : 'stock_lot.unblock',
            ($blokir ? 'Lot diblokir: ' : 'Blokir lot dibuka: ')."{$nama} batch {$k['nomorBatch']} ({$k['satuan']}) di {$k['gudang']}. Alasan: {$alasan}",
            null, [...$k, 'alasan' => $alasan]);

        return $this->satuLot($k);
    }

    /**
     * @param  array{gudang: string, produkId: int, satuan: string, nomorBatch: string}  $k
     * @param  array{jumlah: int, referensiTipe: string, referensiKode: string, catatan: ?string}  $data
     */
    public function buatReservasi(array $k, array $data, ?int $userId): StockReservation
    {
        $this->pastikanAda($k);

        $r = DB::transaction(function () use ($k, $data, $userId) {
            $lot = $this->lotTerkunci($k);
            if ($lot->is_blocked) {
                throw ValidationException::withMessages(['jumlah' => 'Lot ini diblokir sehingga tidak bisa direservasi.']);
            }
            $kedaluwarsa = $this->kedaluwarsa($k);
            if ($kedaluwarsa && $kedaluwarsa->lt(today())) {
                throw ValidationException::withMessages(['jumlah' => 'Lot ini sudah kedaluwarsa sehingga tidak bisa direservasi.']);
            }
            $tersedia = $this->stok->tersedia($k['gudang'], $k['produkId'], $k['satuan'], $k['nomorBatch']);
            if ($data['jumlah'] > $tersedia) {
                throw ValidationException::withMessages(['jumlah' => "Jumlah melebihi stok tersedia ({$tersedia} {$k['satuan']})."]);
            }

            return StockReservation::create([
                'stock_lot_id' => $lot->id, 'jumlah' => $data['jumlah'], 'referensi_tipe' => $data['referensiTipe'],
                'referensi_kode' => $data['referensiKode'], 'catatan' => $data['catatan'], 'status' => StatusReservasi::Aktif, 'created_by' => $userId,
            ]);
        });

        AuditLogService::record($userId, 'stock_reservation.create',
            "Reservasi {$r->jumlah} {$k['satuan']} batch {$k['nomorBatch']} di {$k['gudang']} untuk {$r->referensi_tipe} {$r->referensi_kode}.", null, ['id' => $r->id]);

        return $r->load(['lot.product:id,name,kode_lokal', 'pembuat:id,name', 'pelepas:id,name']);
    }

    public function lepasReservasi(StockReservation $r, string $alasan, ?int $userId): StockReservation
    {
        $r = DB::transaction(function () use ($r, $alasan, $userId) {
            $r = StockReservation::query()->lockForUpdate()->findOrFail($r->id);
            if ($r->status !== StatusReservasi::Aktif) {
                throw ValidationException::withMessages(['alasan' => 'Reservasi ini sudah dilepas.']);
            }
            $r->update(['status' => StatusReservasi::Dilepas, 'dilepas_at' => now(), 'dilepas_by' => $userId, 'alasan_lepas' => $alasan]);

            return $r;
        });

        AuditLogService::record($userId, 'stock_reservation.release', "Reservasi #{$r->id} ({$r->referensi_tipe} {$r->referensi_kode}) dilepas. Alasan: {$alasan}",
            null, ['id' => $r->id]);

        return $r->load(['lot.product:id,name,kode_lokal', 'pembuat:id,name', 'pelepas:id,name']);
    }

    /** Satu baris lot (setelah blokir/buka blokir). @param array{gudang: string, produkId: int, satuan: string, nomorBatch: string} $k */
    public function satuLot(array $k): array
    {
        $baris = DB::table('stock_ledger')
            ->selectRaw('gudang, drug_product_id, satuan, nomor_batch, SUM(jumlah) as fisik, MAX(tanggal_kedaluwarsa) as kedaluwarsa')
            ->where('gudang', $k['gudang'])->where('drug_product_id', $k['produkId'])->where('satuan', $k['satuan'])->where('nomor_batch', $k['nomorBatch'])
            ->groupBy('gudang', 'drug_product_id', 'satuan', 'nomor_batch')->first();

        return $this->lengkapi([$baris])[0];
    }

    /**
     * Lengkapi baris agregat ledger: produk, status blokir, ditahan (retur + reservasi), tersedia, nilai unit.
     *
     * @param  list<object>  $baris
     * @return list<array<string, mixed>>
     */
    private function lengkapi(array $baris): array
    {
        if ($baris === []) {
            return [];
        }
        $kunci = fn ($g, $p, $s, $b) => $g."\0".$p."\0".$s."\0".$b;
        $produkIds = array_values(array_unique(array_map(fn ($b) => (int) $b->drug_product_id, $baris)));
        $produk = DrugProduct::query()->whereIn('id', $produkIds)->get(['id', 'name', 'kode_lokal', 'kelas'])->keyBy('id');

        $lots = StockLot::query()->whereIn('drug_product_id', $produkIds)
            ->withSum('reservasiAktif as ditahan_reservasi', 'jumlah')->get()
            ->keyBy(fn (StockLot $l) => $kunci($l->gudang, $l->drug_product_id, $l->satuan, $l->nomor_batch));

        $harga = $this->hargaTerakhir($produkIds, array_values(array_unique(array_map(fn ($b) => $b->nomor_batch, $baris))));

        $hariIni = today();

        return array_map(function ($b) use ($kunci, $produk, $lots, $harga, $hariIni) {
            $k = $kunci($b->gudang, $b->drug_product_id, $b->satuan, $b->nomor_batch);
            $kHarga = $b->drug_product_id."\0".$b->satuan."\0".$b->nomor_batch;
            $lot = $lots->get($k);
            $pr = $produk->get((int) $b->drug_product_id);
            $fisik = (int) $b->fisik;
            $retur = $this->stok->dicadangkanRetur($b->gudang, (int) $b->drug_product_id, $b->satuan, $b->nomor_batch);
            $reservasi = (int) ($lot?->ditahan_reservasi ?? 0);
            $dokumen = $this->stok->dicadangkanDokumen($b->gudang, (int) $b->drug_product_id, $b->satuan, $b->nomor_batch);
            $ditahan = $retur + $reservasi + $dokumen;
            $kedaluwarsa = $b->kedaluwarsa ? Carbon::parse($b->kedaluwarsa) : null;
            $expired = $kedaluwarsa !== null && $kedaluwarsa->lt($hariIni);
            $kelayakan = $lot?->is_blocked ? KelayakanLot::Diblokir : ($expired ? KelayakanLot::Kedaluwarsa : KelayakanLot::Layak);

            return [
                'kunci' => ['gudang' => $b->gudang, 'produkId' => (string) $b->drug_product_id, 'satuan' => $b->satuan, 'nomorBatch' => $b->nomor_batch],
                'produk' => ['id' => (string) $b->drug_product_id, 'kode' => $pr?->kode_lokal ?? '', 'nama' => $pr?->name ?? '', 'kelas' => $pr?->kelas ?? ''],
                'gudang' => $b->gudang,
                'satuan' => $b->satuan,
                'nomorBatch' => $b->nomor_batch,
                'kedaluwarsa' => $kedaluwarsa?->format('Y-m-d'),
                'kedaluwarsaLewat' => $expired,
                'fisik' => $fisik,
                'ditahan' => $ditahan,
                'ditahanRetur' => $retur,
                'ditahanReservasi' => $reservasi,
                'ditahanDokumen' => $dokumen,
                'tersedia' => $kelayakan === KelayakanLot::Layak ? max(0, $fisik - $ditahan) : 0,
                'nilaiUnit' => $harga->has($kHarga) ? (float) $harga->get($kHarga) : null,
                'kelayakan' => $kelayakan->value,
                'kelayakanLabel' => $kelayakan->label(),
                'diblokir' => (bool) $lot?->is_blocked,
                'alasanBlokir' => $lot?->is_blocked ? $lot->alasan_blokir : null,
            ];
        }, $baris);
    }

    /**
     * Nilai unit = harga masuk terakhir lot (baris GR diposting atau saldo awal), tanpa memandang gudang
     * karena transfer memindahkan lot yang sama ke gudang lain. Kunci: "produkId\0satuan\0nomorBatch".
     *
     * @param  list<int>  $produkIds
     * @param  list<string>  $batch
     * @return Collection<string, string>
     */
    public function hargaTerakhir(array $produkIds, array $batch): Collection
    {
        if ($produkIds === [] || $batch === []) {
            return collect();
        }
        $hargaGr = DB::table('goods_receipt_items as i')->join('goods_receipts as g', 'g.id', '=', 'i.goods_receipt_id')
            ->where('g.status', 'diposting')->whereIn('i.drug_product_id', $produkIds)->whereIn('i.nomor_batch', $batch)
            ->whereNotNull('i.harga_satuan')
            ->get(['i.drug_product_id', 'i.satuan', 'i.nomor_batch', 'i.harga_satuan', 'g.diposting_at as waktu']);
        $hargaSa = DB::table('stock_document_items as i')->join('stock_documents as d', 'd.id', '=', 'i.stock_document_id')
            ->where('d.status', 'diposting')->where('d.jenis', 'saldo_awal')
            ->whereIn('i.drug_product_id', $produkIds)->whereIn('i.nomor_batch', $batch)->whereNotNull('i.harga_satuan')
            ->get(['i.drug_product_id', 'i.satuan', 'i.nomor_batch', 'i.harga_satuan', 'd.diposting_at as waktu']);

        return $hargaGr->concat($hargaSa)->sortBy(fn ($h) => (string) $h->waktu)
            ->mapWithKeys(fn ($h) => [$h->drug_product_id."\0".$h->satuan."\0".$h->nomor_batch => $h->harga_satuan]);
    }

    /** @param array{gudang: string, produkId: int, satuan: string, nomorBatch: string} $k */
    private function pastikanAda(array $k): void
    {
        $ada = StockLedger::query()->where('gudang', $k['gudang'])->where('drug_product_id', $k['produkId'])
            ->where('satuan', $k['satuan'])->where('nomor_batch', $k['nomorBatch'])->exists();
        if (! $ada) {
            throw ValidationException::withMessages(['nomorBatch' => 'Lot tidak ditemukan di buku stok.']);
        }
    }

    /** Baris stock_lots untuk lot ini (dibuat bila belum ada), dikunci sampai transaksi selesai. */
    /** @param array{gudang: string, produkId: int, satuan: string, nomorBatch: string} $k */
    public function lotTerkunci(array $k): StockLot
    {
        $atribut = ['gudang' => $k['gudang'], 'drug_product_id' => $k['produkId'], 'satuan' => $k['satuan'], 'nomor_batch' => $k['nomorBatch']];
        $id = StockLot::query()->firstOrCreate($atribut)->id;

        return StockLot::query()->lockForUpdate()->findOrFail($id);
    }

    private function kedaluwarsa(array $k): ?Carbon
    {
        $t = StockLedger::query()->where('gudang', $k['gudang'])->where('drug_product_id', $k['produkId'])
            ->where('satuan', $k['satuan'])->where('nomor_batch', $k['nomorBatch'])->max('tanggal_kedaluwarsa');

        return $t ? Carbon::parse($t) : null;
    }
}
