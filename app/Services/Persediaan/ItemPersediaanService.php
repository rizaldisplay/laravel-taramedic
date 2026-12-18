<?php

namespace App\Services\Persediaan;

use App\Enums\Farmasi\KelasProduk;
use App\Models\DrugProduct;
use App\Models\DrugProductPackaging;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Persediaan > Obat dan Alkes & BMHP: produk Master Produk (dipilah menurut `kelas`) + saldo agregat semua gudang.
 * Saldo agregat dikonversi ke SATUAN DASAR produk: jumlah ledger x isi kemasan (satuan dasar = 1). Satuan ledger
 * yang tidak dikenal kemasannya tidak dijumlahkan, tetapi ditandai `satuanTakDikenal` dan tetap ada di rincian.
 * Identitas & status produk dikelola di Master Produk; di sini hanya stok minimum.
 */
final class ItemPersediaanService
{
    /** jenis halaman -> kelas produk */
    public const JENIS = [
        'obat' => [KelasProduk::Obat],
        'alkes_bmhp' => [KelasProduk::Alkes, KelasProduk::Bmhp],
    ];

    /**
     * @param  array{jenis: string, kelas: ?string, search: ?string, status: ?string}  $f
     * @return array{0: LengthAwarePaginator, 1: list<array<string, mixed>>}
     */
    public function list(array $f, int $page, int $perPage): array
    {
        $kelas = $f['kelas'] ? [$f['kelas']] : array_map(fn (KelasProduk $k) => $k->value, self::JENIS[$f['jenis']]);

        $p = DrugProduct::query()
            ->whereIn('kelas', $kelas)
            ->when($f['status'], fn ($q, $s) => $q->where('is_active', $s === 'aktif'))
            ->when($f['search'], function ($q, $s) {
                $like = '%'.addcslashes(mb_strtolower($s), '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(kode_lokal) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(kategori) LIKE ?', [$like])->orWhereRaw('LOWER(kfa_code) LIKE ?', [$like]));
            })
            ->orderByDesc('is_active')->orderBy('name')->orderBy('id')
            ->paginate($perPage, ['id', 'kfa_code', 'kode_lokal', 'name', 'kelas', 'jenis_produk', 'kategori', 'satuan_dasar', 'stok_minimum', 'is_active'], 'page', $page);

        return [$p, $this->lengkapi(collect($p->items())->all())];
    }

    public function ubahStokMinimum(DrugProduct $produk, ?int $stokMinimum, ?int $userId): array
    {
        $lama = $produk->stok_minimum;
        $produk->forceFill(['stok_minimum' => $stokMinimum, 'updated_by' => $userId])->save();
        AuditLogService::record($userId, 'persediaan.stok_minimum', "Stok minimum {$produk->name} diubah dari ".($lama ?? 'kosong').' menjadi '.($stokMinimum ?? 'kosong').'.',
            null, ['id' => $produk->id, 'lama' => $lama, 'baru' => $stokMinimum]);

        return $this->lengkapi([$produk])[0];
    }

    /**
     * Saldo agregat (satuan dasar) + status stok minimum per produk. Dipakai juga oleh Dashboard Persediaan.
     *
     * @param  list<DrugProduct>  $produk
     * @return list<array<string, mixed>>
     */
    public function lengkapi(array $produk): array
    {
        if ($produk === []) {
            return [];
        }
        $ids = array_map(fn (DrugProduct $p) => $p->id, $produk);

        $saldo = DB::table('stock_ledger')->whereIn('drug_product_id', $ids)
            ->selectRaw('drug_product_id, satuan, SUM(jumlah) as jumlah')
            ->groupBy('drug_product_id', 'satuan')->get()->groupBy('drug_product_id');
        $batch = DB::table('stock_ledger')->whereIn('drug_product_id', $ids)
            ->select('drug_product_id', 'gudang', 'satuan', 'nomor_batch')
            ->groupBy('drug_product_id', 'gudang', 'satuan', 'nomor_batch')->havingRaw('SUM(jumlah) > 0')
            ->get()->countBy('drug_product_id');
        // Isi kemasan per produk + satuan (huruf kecil); kemasan nonaktif tetap dipakai untuk saldo lama.
        $isi = DrugProductPackaging::query()->whereIn('drug_product_id', $ids)->get(['drug_product_id', 'satuan', 'isi'])
            ->mapWithKeys(fn ($k) => [$k->drug_product_id."\0".mb_strtolower($k->satuan) => (int) $k->isi]);

        return array_map(function (DrugProduct $p) use ($saldo, $batch, $isi) {
            $agregat = 0;
            $takDikenal = false;
            $rincian = [];
            foreach ($saldo->get($p->id, collect()) as $s) {
                $jumlah = (int) $s->jumlah;
                if ($jumlah === 0) {
                    continue;
                }
                $rincian[] = ['satuan' => $s->satuan, 'jumlah' => $jumlah];
                $faktor = $p->satuan_dasar && mb_strtolower($s->satuan) === mb_strtolower($p->satuan_dasar)
                    ? 1 : ($isi[$p->id."\0".mb_strtolower($s->satuan)] ?? null);
                if ($faktor === null) {
                    $takDikenal = true;
                } else {
                    $agregat += $jumlah * $faktor;
                }
            }

            return [
                'id' => (string) $p->id,
                'kode' => $p->kode_lokal,
                'nama' => $p->name,
                'kelas' => $p->kelas,
                'jenisProduk' => $p->jenis_produk,
                'kategori' => $p->kategori,
                'kodeKfa' => $p->kfa_code,
                'satuanDasar' => $p->satuan_dasar,
                'saldoAgregat' => $agregat,
                'saldoPerSatuan' => $rincian,
                'satuanTakDikenal' => $takDikenal,
                'jumlahBatch' => (int) ($batch[$p->id] ?? 0),
                'stokMinimum' => $p->stok_minimum,
                'dibawahMinimum' => $p->stok_minimum !== null && $p->stok_minimum > 0 && $agregat < $p->stok_minimum,
                'status' => $p->is_active ? 'aktif' : 'nonaktif',
            ];
        }, $produk);
    }
}
