<?php

namespace App\Http\Resources\Farmasi;

use App\Models\DrugPriceHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Satu baris riwayat perubahan tarif (semua tarif). Eager load: price.product.
 * jenisPerubahan: dibuat -> Tarif Baru; diubah -> Perubahan Tarif; status -> Perubahan Status.
 *
 * @mixin DrugPriceHistory
 */
class RiwayatTarifFarmasiResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $price = $this->price;
        $perubahan = collect($this->perubahan ?? [])->keyBy('field');
        $tarif = $perubahan->get('tarif');
        $status = $perubahan->get('status');

        $jenis = match ($this->aksi) {
            'dibuat' => 'Tarif Baru',
            'diubah' => 'Perubahan Tarif',
            default => 'Perubahan Status',
        };

        return [
            'id' => $this->id,
            'waktu' => $this->created_at?->toIso8601String(),
            'tarifId' => $price->id,
            'kodeObat' => $price->product->kode_lokal,
            'namaObat' => $price->product->name,
            'penjamin' => $price->penjamin->value,
            'satuan' => $price->satuan,
            'jenisPerubahan' => $jenis,
            'tarifLama' => $this->aksi === 'dibuat' ? null : (int) ($tarif['dari'] ?? $price->tarif),
            'tarifBaru' => (int) ($tarif['ke'] ?? $price->tarif),
            'masaBerlaku' => substr((string) $price->berlaku_mulai, 0, 10).' - '
                .($price->berlaku_sampai ? substr((string) $price->berlaku_sampai, 0, 10) : 'seterusnya'),
            'statusBaru' => $status['ke'] ?? TarifFarmasiResource::statusOf($price),
            'keterangan' => $price->catatan ?: ($price->sumber ?: collect($this->perubahan ?? [])->pluck('label')->implode(', ')),
            'oleh' => $this->user_name ?? 'Sistem',
            'perubahan' => $this->perubahan ?? [],
        ];
    }
}
