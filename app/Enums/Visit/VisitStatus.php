<?php

namespace App\Enums\Visit;

/**
 * Status kunjungan di poli rawat jalan. Nilai = teks yang tersimpan di
 * `visits.status` (kunjungan baru bernilai "Terdaftar").
 *
 * Padanan FHIR R4 Encounter.status (SATUSEHAT rawat jalan):
 * arrived (sampai/menunggu) → in-progress (dilayani) → finished; cancelled.
 */
enum VisitStatus: string
{
    case Terdaftar = 'Terdaftar';
    case Dipanggil = 'Dipanggil';
    case Dilewati = 'Dilewati';
    case Dilayani = 'Dilayani';
    case Selesai = 'Selesai';
    case Batal = 'Batal';

    public function label(): string
    {
        return match ($this) {
            self::Terdaftar => 'Menunggu',
            self::Dipanggil => 'Dipanggil',
            self::Dilewati => 'Dilewati',
            self::Dilayani => 'Sedang Dilayani',
            self::Selesai => 'Selesai',
            self::Batal => 'Batal',
        };
    }

    public function fhir(): string
    {
        return match ($this) {
            self::Terdaftar, self::Dipanggil, self::Dilewati => 'arrived',
            self::Dilayani => 'in-progress',
            self::Selesai => 'finished',
            self::Batal => 'cancelled',
        };
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Selesai, self::Batal], true);
    }

    /** Boleh dipanggil (pertama kali, ulang, atau setelah dilewati). */
    public function callable(): bool
    {
        return in_array($this, [self::Terdaftar, self::Dipanggil, self::Dilewati], true);
    }

    /**
     * Perubahan status lewat PATCH status (panggil memakai endpoint sendiri).
     *
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Terdaftar => [self::Batal],
            self::Dipanggil => [self::Dilayani, self::Dilewati, self::Batal],
            self::Dilewati => [self::Batal],
            self::Dilayani => [self::Selesai],
            self::Selesai, self::Batal => [],
        };
    }

    /** Masih antre di poli (belum dilayani dan belum final). @return list<string> */
    public static function antre(): array
    {
        return [self::Terdaftar->value, self::Dipanggil->value, self::Dilewati->value];
    }

    /** Status lama/tak dikenal dianggap masih menunggu. */
    public static function of(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Terdaftar;
    }
}
