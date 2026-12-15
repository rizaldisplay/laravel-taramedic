<?php

namespace App\Enums\InformasiKlinik;

/** Area informasi pada layar antrean. Label = judul tab di frontend. */
enum KategoriInformasi: string
{
    case TeksBerjalan = 'teks_berjalan';
    case JamOperasional = 'jam_operasional';
    case ReservasiLayanan = 'reservasi_layanan';

    public function label(): string
    {
        return match ($this) {
            self::TeksBerjalan => 'Teks berjalan',
            self::JamOperasional => 'Jam operasional',
            self::ReservasiLayanan => 'Reservasi layanan',
        };
    }
}
