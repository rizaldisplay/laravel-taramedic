<?php

namespace App\Http\Resources\PembayaranPemasok;

use App\Enums\Pengadaan\StatusPembayaran;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\SupplierPaymentLog;
use App\Services\Pengadaan\PembayaranPemasokService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupplierPayment */
class PembayaranResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(PembayaranPemasokService::RELASI);
        $milik = $request->user()?->can('manage', $this->resource) ?? false;
        $draft = $this->status === StatusPembayaran::Draft;

        return [
            'id' => (string) $this->id,
            'nomor' => $this->nomor,
            'pemasok' => ['id' => (string) $this->supplier_id, 'kode' => $this->supplier?->kode ?? '', 'nama' => $this->supplier?->nama ?? ''],
            'tanggalBayar' => $this->tanggal_bayar?->format('Y-m-d'),
            'metode' => $this->metode->value,
            'metodeLabel' => $this->metode->label(),
            'referensi' => $this->referensi,
            'catatan' => $this->catatan,
            'total' => (float) $this->total,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'alokasi' => $this->allocations->map(fn (SupplierPaymentAllocation $a) => [
                'id' => (string) $a->id,
                'fakturId' => (string) $a->supplier_invoice_id,
                'nomor' => $a->faktur?->nomor ?? '',
                'nomorFaktur' => $a->faktur?->nomor_faktur ?? '',
                'jatuhTempo' => $a->faktur?->jatuh_tempo?->format('Y-m-d'),
                'statusFaktur' => $a->faktur?->status->value,
                'jumlah' => (float) $a->jumlah,
            ])->values(),
            'riwayat' => $this->logs->sortByDesc('id')->map(fn (SupplierPaymentLog $l) => [
                'id' => (string) $l->id,
                'tipe' => $l->aksi->value,
                'judul' => $l->aksi->label(),
                'waktu' => $l->created_at?->toIso8601String(),
                'aktor' => $l->user?->name ?? 'Sistem',
                'catatan' => $l->catatan,
            ])->values(),
            'pembuat' => ['id' => (string) $this->created_by, 'nama' => $this->pembuat?->name ?? '-'],
            'dibuatPada' => $this->created_at?->toIso8601String(),
            'diajukanPada' => $this->diajukan_at?->toIso8601String(),
            'diputuskanPada' => $this->diputuskan_at?->toIso8601String(),
            'alasanBatal' => $this->alasan_batal,
            'persetujuan' => $this->approval ? [
                'id' => (string) $this->approval->id,
                'nomor' => $this->approval->nomor,
                'status' => $this->approval->status->value,
                'statusLabel' => $this->approval->status->label(),
                'tahapAktif' => $this->approval->tahap_aktif,
            ] : null,
            'bisaUbah' => $milik && $draft,
            'bisaAjukan' => $milik && $draft,
            'bisaBatalkan' => $milik && $draft,
            'bisaTarik' => $milik && $this->status === StatusPembayaran::MenungguPersetujuan,
        ];
    }
}
