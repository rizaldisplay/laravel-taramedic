<?php

namespace App\Enums\Farmasi;

/**
 * Jenis baris tabel `pharmacy_references`.
 *
 * Delapan jenis pertama = referensi kanonis (halaman Referensi Farmasi). `formularium`, `obat_khusus`,
 * dan `template_racikan` punya halaman sendiri tetapi memakai tabel & endpoint yang sama.
 * `sistemKode()` = system FHIR untuk `kode` (null = kode lokal).
 */
enum JenisReferensiFarmasi: string
{
    case BahanAktif = 'bahan_aktif';
    case BentukSediaan = 'bentuk_sediaan';
    case Signa = 'signa';
    case RutePemberian = 'rute_pemberian';
    case Satuan = 'satuan';
    case GolonganObat = 'golongan_obat';
    case KategoriProduk = 'kategori_produk';
    case SubkategoriProduk = 'subkategori_produk';
    case Formularium = 'formularium';
    case ObatKhusus = 'obat_khusus';
    case TemplateRacikan = 'template_racikan';

    public const SISTEM_KFA = 'http://sys-ids.kemkes.go.id/kfa';

    public const SISTEM_BENTUK_SEDIAAN = 'http://terminology.kemkes.go.id/CodeSystem/medication-form';

    public const SISTEM_ATC = 'http://www.whocc.no/atc';

    public function label(): string
    {
        return match ($this) {
            self::BahanAktif => 'Bahan Aktif',
            self::BentukSediaan => 'Bentuk Sediaan',
            self::Signa => 'Signa',
            self::RutePemberian => 'Rute Pemberian',
            self::Satuan => 'Satuan',
            self::GolonganObat => 'Golongan Obat',
            self::KategoriProduk => 'Kategori Produk',
            self::SubkategoriProduk => 'Subkategori Produk',
            self::Formularium => 'Formularium & Restriksi',
            self::ObatKhusus => 'Obat Khusus',
            self::TemplateRacikan => 'Template Racikan',
        };
    }

    public function sistemKode(): ?string
    {
        return match ($this) {
            self::BahanAktif => self::SISTEM_KFA,
            self::BentukSediaan => self::SISTEM_BENTUK_SEDIAAN,
            default => null,
        };
    }

    /** Referensi kanonis = tampil di halaman Referensi Farmasi. */
    public function kanonis(): bool
    {
        return ! in_array($this, [self::Formularium, self::ObatKhusus, self::TemplateRacikan], true);
    }

    /**
     * Pola kode wajib. Bahan aktif = kode KFA zat aktif (91 + 6 digit, Medication.ingredient);
     * bentuk sediaan = kode medication-form Kemenkes (BS + 3 digit, Medication.form).
     */
    public function polaKode(): string
    {
        return match ($this) {
            self::BahanAktif => '/^91\d{6}$/',
            self::BentukSediaan => '/^BS\d{3}$/',
            default => '/^[A-Z0-9][A-Z0-9._\/-]{0,39}$/',
        };
    }

    public function pesanPolaKode(): string
    {
        return match ($this) {
            self::BahanAktif => 'Kode bahan aktif harus kode KFA zat aktif (91 diikuti 6 digit).',
            self::BentukSediaan => 'Kode bentuk sediaan harus kode Kemenkes medication-form (BS diikuti 3 digit).',
            default => 'Kode hanya boleh huruf besar, angka, titik, garis miring, dan tanda hubung (maks. 40).',
        };
    }

    /** @return list<self> */
    public static function kanonisCases(): array
    {
        return array_values(array_filter(self::cases(), fn (self $j) => $j->kanonis()));
    }
}
