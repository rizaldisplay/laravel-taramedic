<?php

namespace App\Enums\Approval;

/**
 * Jenis dokumen yang bisa diajukan ke Pusat Persetujuan. Modul sumber
 * memanggil `SubmitApprovalRequest` dengan salah satu nilai ini.
 */
enum JenisDokumen: string
{
    case PurchaseOrder = 'purchase_order';
    case PermintaanPengadaan = 'permintaan_pengadaan';
    case ReturPemasok = 'retur_pemasok';
    case FakturPemasok = 'faktur_pemasok';
    case PembayaranPemasok = 'pembayaran_pemasok';
    case PenyesuaianStok = 'penyesuaian_stok';
    case PemusnahanObat = 'pemusnahan_obat';
    case KoreksiCatatanKlinis = 'koreksi_catatan_klinis';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseOrder => 'Purchase Order',
            self::PermintaanPengadaan => 'Permintaan Pengadaan',
            self::ReturPemasok => 'Retur Pemasok',
            self::FakturPemasok => 'Faktur Pemasok',
            self::PembayaranPemasok => 'Pembayaran Pemasok',
            self::PenyesuaianStok => 'Penyesuaian Stok',
            self::PemusnahanObat => 'Pemusnahan Obat / BHP',
            self::KoreksiCatatanKlinis => 'Koreksi Catatan Klinis',
        };
    }

    public function modul(): string
    {
        return match ($this) {
            self::PurchaseOrder, self::PermintaanPengadaan, self::ReturPemasok,
            self::FakturPemasok, self::PembayaranPemasok => 'Pembelian & Pengadaan',
            self::PenyesuaianStok, self::PemusnahanObat => 'Persediaan',
            self::KoreksiCatatanKlinis => 'Rekam Medis',
        };
    }

    /** Pembayaran & pemusnahan bersifat final: hanya Setuju / Tolak. */
    public function bisaDikembalikan(): bool
    {
        return ! in_array($this, [self::PembayaranPemasok, self::PemusnahanObat], true);
    }

    /** @return list<Keputusan> */
    public function keputusan(): array
    {
        return $this->bisaDikembalikan()
            ? [Keputusan::Setuju, Keputusan::Kembalikan, Keputusan::Tolak]
            : [Keputusan::Setuju, Keputusan::Tolak];
    }

    /** @return array{kode: string, label: string, modul: string} */
    public function toOption(): array
    {
        return ['kode' => $this->value, 'label' => $this->label(), 'modul' => $this->modul()];
    }
}
