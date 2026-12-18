<?php

namespace App\Enums\Persediaan;

use App\Support\HasOptions;

/** medical_asset_events.jenis. `registrasi` & `ubah_data` dicatat sistem, sisanya dipilih pengguna. */
enum JenisEventAlat: string
{
    use HasOptions;

    case Registrasi = 'registrasi';
    case Sterilisasi = 'sterilisasi';
    case Kalibrasi = 'kalibrasi';
    case MutasiLokasi = 'mutasi_lokasi';
    case Pemeliharaan = 'pemeliharaan';
    case PerubahanStatus = 'perubahan_status';
    case UbahData = 'ubah_data';

    public function label(): string
    {
        return match ($this) {
            self::Registrasi => 'Registrasi Awal',
            self::Sterilisasi => 'Sterilisasi',
            self::Kalibrasi => 'Kalibrasi',
            self::MutasiLokasi => 'Mutasi Lokasi',
            self::Pemeliharaan => 'Pemeliharaan',
            self::PerubahanStatus => 'Perubahan Status',
            self::UbahData => 'Ubah Data',
        };
    }

    /** Jenis yang boleh dicatat lewat POST /alat-reusable/{id}/event. @return list<self> */
    public static function manual(): array
    {
        return [self::Sterilisasi, self::Kalibrasi, self::MutasiLokasi, self::Pemeliharaan, self::PerubahanStatus];
    }
}
