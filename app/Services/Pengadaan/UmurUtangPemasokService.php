<?php

namespace App\Services\Pengadaan;

use App\Enums\Pengadaan\StatusFaktur;
use App\Models\SupplierInvoice;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Umur Utang Pemasok (laporan hanya-baca). Isi: faktur diposting yang masih punya sisa (belum_dibayar /
 * dibayar_sebagian), dikelompokkan menurut lama lewat jatuh tempo per hari ini:
 *   belum_jatuh_tempo (jatuh tempo >= hari ini), 1_30_hari, 31_60_hari, 61_90_hari, lebih_90_hari.
 * Rentang diterjemahkan ke batas tanggal jatuh_tempo agar filter & ringkasan jalan di semua engine database.
 */
final class UmurUtangPemasokService
{
    /** Kunci rentang => [minimal hari terlambat, maksimal hari terlambat (null = tanpa batas)]. */
    public const RENTANG = [
        'belum_jatuh_tempo' => [null, 0],
        '1_30_hari' => [1, 30],
        '31_60_hari' => [31, 60],
        '61_90_hari' => [61, 90],
        'lebih_90_hari' => [91, null],
    ];

    /** @param  array{search: ?string, rentang: ?string}  $f */
    public function list(array $f, int $page, int $perPage, Carbon $posisi): LengthAwarePaginator
    {
        return $this->terbuka($posisi, $f)
            ->with(['supplier:id,kode,nama', 'penerimaan:id,nomor', 'alokasiDiproses'])
            ->when($f['rentang'], fn ($q, $r) => $this->dalamRentang($q, $r, $posisi))
            ->orderBy('jatuh_tempo')->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Jumlah faktur & total sisa per rentang (mengikuti pencarian, tidak mengikuti filter rentang).
     *
     * @param  array{search: ?string, rentang: ?string}  $f
     * @return array{rentang: array<string, array{jumlah: int, sisa: float}>, totalSisa: float, totalFaktur: int}
     */
    public function ringkasan(array $f, Carbon $posisi): array
    {
        $hasil = [];
        $totalSen = 0;
        $totalFaktur = 0;
        foreach (array_keys(self::RENTANG) as $kunci) {
            $q = $this->dalamRentang($this->terbuka($posisi, $f), $kunci, $posisi);
            $jumlah = (clone $q)->count();
            $sen = (int) round(((float) (clone $q)->sum(DB::raw('total - dibayar'))) * 100);
            $hasil[$kunci] = ['jumlah' => $jumlah, 'sisa' => $sen / 100];
            $totalSen += $sen;
            $totalFaktur += $jumlah;
        }

        return ['rentang' => $hasil, 'totalSisa' => $totalSen / 100, 'totalFaktur' => $totalFaktur];
    }

    /** Kunci rentang untuk faktur tertentu (dipakai resource). */
    public static function rentangUntuk(int $hariTerlambat): string
    {
        foreach (self::RENTANG as $kunci => [$min, $max]) {
            if (($min === null || $hariTerlambat >= $min) && ($max === null || $hariTerlambat <= $max)) {
                return $kunci;
            }
        }

        return 'lebih_90_hari';
    }

    /** Hari lewat jatuh tempo per tanggal posisi (negatif = belum jatuh tempo). */
    public static function hariTerlambat(SupplierInvoice $faktur, Carbon $posisi): int
    {
        return (int) $faktur->jatuh_tempo->copy()->startOfDay()->diffInDays($posisi->copy()->startOfDay(), false);
    }

    /** @param  array{search: ?string, rentang: ?string}  $f */
    private function terbuka(Carbon $posisi, array $f): Builder
    {
        return SupplierInvoice::query()
            ->whereIn('status', [StatusFaktur::BelumDibayar->value, StatusFaktur::DibayarSebagian->value])
            ->whereColumn('total', '>', 'dibayar')
            ->when($f['search'], fn ($q, $s) => $q->search($s));
    }

    private function dalamRentang(Builder $q, string $kunci, Carbon $posisi): Builder
    {
        [$min, $max] = self::RENTANG[$kunci];
        $hari = $posisi->copy()->startOfDay();

        // Terlambat N hari  <=>  jatuh_tempo = posisi - N hari.
        return $q
            ->when($max !== null, fn ($q) => $q->whereDate('jatuh_tempo', '>=', $hari->copy()->subDays($max)->toDateString()))
            ->when($min !== null, fn ($q) => $q->whereDate('jatuh_tempo', '<=', $hari->copy()->subDays($min)->toDateString()));
    }
}
