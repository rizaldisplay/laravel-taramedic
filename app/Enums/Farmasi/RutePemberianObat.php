<?php

namespace App\Enums\Farmasi;

/**
 * Rute pemberian pada form Produk Obat. Kode = kode lokal (sama dengan referensi rute & Referensi Klinis);
 * `atc()` = kode rute ATC (http://www.whocc.no/atc) yang dipakai contoh MedicationRequest SATUSEHAT.
 * Topikal tidak punya kode rute ATC sehingga hanya tercatat sebagai peringatan.
 */
enum RutePemberianObat: string
{
    case Inhalasi = 'Inhalasi';
    case Intramuskular = 'Intramuskular';
    case Intravena = 'Intravena';
    case Oral = 'Oral';
    case Topikal = 'Topikal';

    public function kode(): string
    {
        return match ($this) {
            self::Inhalasi => 'INH',
            self::Intramuskular => 'IM',
            self::Intravena => 'IV',
            self::Oral => 'PO',
            self::Topikal => 'TOP',
        };
    }

    /** @return array{code: string, display: string}|null */
    public function atc(): ?array
    {
        return match ($this) {
            self::Oral => ['code' => 'O', 'display' => 'Oral'],
            self::Intravena, self::Intramuskular => ['code' => 'P', 'display' => 'Parenteral'],
            self::Inhalasi => ['code' => 'Inhal', 'display' => 'Inhalation'],
            self::Topikal => null,
        };
    }

    public static function fromKode(string $kode): ?self
    {
        foreach (self::cases() as $r) {
            if ($r->kode() === strtoupper($kode)) {
                return $r;
            }
        }

        return null;
    }
}
