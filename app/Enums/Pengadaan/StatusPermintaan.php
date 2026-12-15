<?php

namespace App\Enums\Pengadaan;

use App\Support\HasOptions;

/** procurement_requests.status; label = teks pill di frontend (permintaan-pengadaan). */
enum StatusPermintaan: string
{
    use HasOptions;

    case Draft = 'draft';
    case MenungguTinjauan = 'menunggu_tinjauan';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';
    case DikonversiPo = 'dikonversi_po';   // diisi modul Purchase Order (belum ada)

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::MenungguTinjauan => 'Menunggu Tinjauan',
            self::Disetujui => 'Disetujui',
            self::Ditolak => 'Ditolak',
            self::DikonversiPo => 'Jadi PO',
        };
    }
}
