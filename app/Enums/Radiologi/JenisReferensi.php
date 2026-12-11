<?php

namespace App\Enums\Radiologi;

/** Jenis data referensi radiologi (tabel radiology_references, kolom jenis). */
enum JenisReferensi: string
{
    case Kategori = 'kategori';
    case Modalitas = 'modalitas';
    case Proyeksi = 'proyeksi';
    case LokasiAnatomi = 'lokasi_anatomi';
    case BahanKontras = 'bahan_kontras';
    case Alat = 'alat';
    case Parameter = 'parameter';

    public function label(): string
    {
        return match ($this) {
            self::Kategori => 'Kategori',
            self::Modalitas => 'Modalitas',
            self::Proyeksi => 'Proyeksi / View',
            self::LokasiAnatomi => 'Lokasi Anatomi',
            self::BahanKontras => 'Bahan Kontras',
            self::Alat => 'Alat',
            self::Parameter => 'Definisi Parameter',
        };
    }

    /** Sistem kode standar yang dipakai SATUSEHAT untuk jenis ini (null = tidak ada). */
    public function sistemKode(): ?string
    {
        return match ($this) {
            self::Modalitas => 'DICOM',
            self::LokasiAnatomi => 'SNOMED CT',
            self::BahanKontras => 'KFA',
            default => null,
        };
    }
}
