<?php

namespace App\Services\Persediaan;

use App\Enums\Farmasi\KelasProduk;
use App\Enums\Persediaan\StatusDokumenStok;
use App\Models\DrugProduct;
use App\Models\StockDocument;
use App\Models\StockLot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Persediaan > Dashboard: ringkasan hanya-baca dari data yang sudah ada (stock_ledger, stok minimum produk,
 * blokir lot, dokumen stok menunggu persetujuan, alat reusable). Tidak ada tabel sendiri.
 */
final class DashboardPersediaanService
{
    /** Lot dianggap segera kedaluwarsa bila ED <= hari ini + N hari. */
    public const HARI_SEGERA_KEDALUWARSA = 90;

    private const BATAS_DAFTAR = 10;

    public function __construct(
        private readonly ItemPersediaanService $item,
        private readonly SaldoBatchService $saldoBatch,
        private readonly TransaksiStokService $transaksi,
        private readonly AlatReusableService $alat,
    ) {}

    /** @return array<string, mixed> */
    public function ringkasan(bool $denganAlat): array
    {
        $kelas = array_map(fn (KelasProduk $k) => $k->value, KelasProduk::cases());
        $hariIni = today();
        $batasSegera = today()->addDays(self::HARI_SEGERA_KEDALUWARSA);

        // Semua lot bersaldo positif (fisik) dengan tanggal kedaluwarsa.
        $lot = DB::table('stock_ledger as l')->join('drug_products as p', 'p.id', '=', 'l.drug_product_id')
            ->whereIn('p.kelas', $kelas)
            ->selectRaw('l.gudang, l.drug_product_id, l.satuan, l.nomor_batch, SUM(l.jumlah) as fisik, MAX(l.tanggal_kedaluwarsa) as kedaluwarsa')
            ->groupBy('l.gudang', 'l.drug_product_id', 'l.satuan', 'l.nomor_batch')
            ->havingRaw('SUM(l.jumlah) > 0')->get();

        // Nilai stok = fisik x harga masuk terakhir lot; lot tanpa harga dihitung terpisah.
        $nilai = 0.0;
        $tanpaHarga = 0;
        foreach ($lot->chunk(300) as $potong) {
            $harga = $this->saldoBatch->hargaTerakhir(
                $potong->pluck('drug_product_id')->map(fn ($v) => (int) $v)->unique()->values()->all(),
                $potong->pluck('nomor_batch')->unique()->values()->all(),
            );
            foreach ($potong as $b) {
                $h = $harga->get($b->drug_product_id."\0".$b->satuan."\0".$b->nomor_batch);
                $h === null ? $tanpaHarga++ : $nilai += (int) $b->fisik * (float) $h;
            }
        }

        $diblokir = StockLot::query()->where('is_blocked', true)->get(['gudang', 'drug_product_id', 'satuan', 'nomor_batch'])
            ->mapWithKeys(fn (StockLot $l) => [$l->gudang."\0".$l->drug_product_id."\0".$l->satuan."\0".$l->nomor_batch => true]);
        $kunci = fn ($b) => $b->gudang."\0".$b->drug_product_id."\0".$b->satuan."\0".$b->nomor_batch;

        $perhatian = $lot->filter(fn ($b) => $b->kedaluwarsa !== null && Carbon::parse($b->kedaluwarsa)->lte($batasSegera))
            ->sortBy(fn ($b) => (string) $b->kedaluwarsa)->values();
        $kedaluwarsa = $perhatian->filter(fn ($b) => Carbon::parse($b->kedaluwarsa)->lt($hariIni))->count();

        // Stok menipis: produk aktif dengan stok minimum, saldo agregat (satuan dasar) di bawahnya.
        $dipantau = DrugProduct::query()->whereIn('kelas', $kelas)->where('is_active', true)->where('stok_minimum', '>', 0)
            ->orderBy('name')->get(['id', 'kfa_code', 'kode_lokal', 'name', 'kelas', 'jenis_produk', 'kategori', 'satuan_dasar', 'stok_minimum', 'is_active']);
        $menipis = collect($dipantau->isEmpty() ? [] : $this->item->lengkapi($dipantau->all()))
            ->filter(fn ($i) => $i['dibawahMinimum'])
            ->sortBy(fn ($i) => $i['saldoAgregat'] / max(1, $i['stokMinimum']))->values();

        return [
            'ringkasan' => [
                'totalProduk' => DrugProduct::query()->whereIn('kelas', $kelas)->where('is_active', true)->count(),
                'produkTersedia' => $lot->pluck('drug_product_id')->unique()->count(),
                'nilaiStok' => round($nilai, 2),
                'lotTanpaHarga' => $tanpaHarga,
                'stokMenipis' => $menipis->count(),
                'jumlahLot' => $lot->count(),
            ],
            'stokMenipis' => $menipis->take(self::BATAS_DAFTAR)->map(fn ($i) => [
                'id' => $i['id'], 'kode' => $i['kode'], 'nama' => $i['nama'], 'kelas' => $i['kelas'],
                'saldo' => $i['saldoAgregat'], 'stokMinimum' => $i['stokMinimum'], 'satuanDasar' => $i['satuanDasar'],
                'satuanTakDikenal' => $i['satuanTakDikenal'],
            ])->all(),
            'lot' => [
                'kedaluwarsa' => $kedaluwarsa,
                'segeraKedaluwarsa' => $perhatian->count() - $kedaluwarsa,
                'diblokir' => $lot->filter(fn ($b) => $diblokir->has($kunci($b)))->count(),
                'hariSegera' => self::HARI_SEGERA_KEDALUWARSA,
            ],
            'lotKedaluwarsa' => $this->barisLot($perhatian->take(self::BATAS_DAFTAR)->all(), $diblokir, $kunci),
            'persetujuan' => [
                'menunggu' => StockDocument::query()->where('status', StatusDokumenStok::MenungguPersetujuan->value)->count(),
            ],
            'alat' => $denganAlat ? array_intersect_key($this->alat->ringkasan(), array_flip(['total', 'kalibrasiJatuhTempo', 'kalibrasiLewat', 'rusak'])) : null,
            'aktivitas' => $this->aktivitas(),
            'diperbaruiPada' => now()->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function barisLot(array $baris, $diblokir, callable $kunci): array
    {
        $produk = DrugProduct::query()->whereIn('id', array_map(fn ($b) => (int) $b->drug_product_id, $baris))
            ->get(['id', 'name', 'kode_lokal'])->keyBy('id');
        $hariIni = today();

        return array_map(fn ($b) => [
            'produk' => ['id' => (string) $b->drug_product_id, 'kode' => $produk->get((int) $b->drug_product_id)?->kode_lokal ?? '',
                'nama' => $produk->get((int) $b->drug_product_id)?->name ?? ''],
            'gudang' => $b->gudang,
            'satuan' => $b->satuan,
            'nomorBatch' => $b->nomor_batch,
            'kedaluwarsa' => Carbon::parse($b->kedaluwarsa)->format('Y-m-d'),
            'sisaHari' => (int) $hariIni->diffInDays(Carbon::parse($b->kedaluwarsa)->startOfDay(), false),
            'fisik' => (int) $b->fisik,
            'diblokir' => $diblokir->has($kunci($b)),
        ], $baris);
    }

    /** Mutasi ledger terbaru + saldo lot setelah mutasi itu. @return list<array<string, mixed>> */
    private function aktivitas(): array
    {
        [, $data] = $this->transaksi->mutasi(['area' => null, 'gudang' => null, 'search' => null], 1, 8);

        return array_map(function (array $m) {
            $m['saldoAkhir'] = (int) DB::table('stock_ledger')->where('gudang', $m['gudang'])->where('drug_product_id', (int) $m['produk']['id'])
                ->where('satuan', $m['satuan'])->where('nomor_batch', $m['nomorBatch'])->where('id', '<=', (int) $m['id'])->sum('jumlah');

            return $m;
        }, $data);
    }
}
