<?php

namespace App\Support\Tarif;

use App\Enums\Tarif\Penjamin;
use Illuminate\Database\Eloquent\Model;

/**
 * Tarif bermasa berlaku: tarif lama tidak ditimpa. Perubahan menutup baris aktif
 * (`berlaku_sampai`) dan membuat baris baru; koreksi di hari yang sama mengubah baris yang sama.
 * Baris aktif = `berlaku_sampai` null. Panggil di dalam transaksi.
 */
final class RiwayatTarif
{
    /**
     * @param  class-string<Model>  $model  model tarif (kolom: {fk}, penjamin, nominal, berlaku_mulai, berlaku_sampai, created_by)
     * @return string|null catatan riwayat, null bila tidak berubah
     */
    public static function set(string $model, string $fk, int $ownerId, Penjamin $j, mixed $nominal, ?int $userId): ?string
    {
        $nominal = $nominal === null || $nominal === '' ? null : round((float) $nominal, 2);
        $kini = $model::query()->where($fk, $ownerId)->where('penjamin', $j->value)
            ->whereNull('berlaku_sampai')->lockForUpdate()->first();
        $lama = $kini ? (float) $kini->nominal : null;
        if ($lama === $nominal) {
            return null;
        }

        $hariIni = now()->startOfDay();
        if ($kini && $kini->berlaku_mulai->gte($hariIni)) {
            $nominal === null ? $kini->forceFill(['berlaku_sampai' => $hariIni])->save() : $kini->update(['nominal' => $nominal]);
        } else {
            $kini?->forceFill(['berlaku_sampai' => $hariIni->copy()->subDay()])->save();
            if ($nominal !== null) {
                $model::query()->create([
                    $fk => $ownerId, 'penjamin' => $j->value, 'nominal' => $nominal,
                    'berlaku_mulai' => $hariIni, 'created_by' => $userId,
                ]);
            }
        }

        return "Tarif {$j->label()} diubah dari ".self::rupiah($lama).' menjadi '.self::rupiah($nominal).'.';
    }

    public static function rupiah(?float $n): string
    {
        return $n === null ? 'belum diatur' : 'Rp '.number_format($n, 0, ',', '.');
    }
}
