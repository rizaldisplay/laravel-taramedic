<?php

namespace App\Enums\Pengadaan;

use App\Support\HasOptions;

/** purchase_orders.status; label = teks pill di frontend (pesanan-pembelian). */
enum StatusPesanan: string
{
    use HasOptions;

    case Draft = 'draft';
    case Diajukan = 'diajukan';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';
    case DiterimaSebagian = 'diterima_sebagian';   // diisi PenerimaanBarangService saat posting
    case DiterimaPenuh = 'diterima_penuh';         // diisi PenerimaanBarangService saat posting
    case Ditutup = 'ditutup';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::Diajukan => 'Diajukan',
            self::Disetujui => 'Disetujui',
            self::Ditolak => 'Ditolak',
            self::DiterimaSebagian => 'Diterima Sebagian',
            self::DiterimaPenuh => 'Diterima Penuh',
            self::Ditutup => 'Ditutup',
        };
    }

    /** PO yang masih "memakai" permintaan pengadaannya (permintaan tidak bisa dibuatkan PO lain). */
    public function memakaiPermintaan(): bool
    {
        return $this !== self::Ditolak;
    }

    public function bisaDitutup(): bool
    {
        return in_array($this, [self::Disetujui, self::DiterimaSebagian], true);
    }

    /** PO yang barangnya masih bisa diterima lewat modul Penerimaan Barang. */
    public function bisaDiterima(): bool
    {
        return in_array($this, [self::Disetujui, self::DiterimaSebagian], true);
    }
}
