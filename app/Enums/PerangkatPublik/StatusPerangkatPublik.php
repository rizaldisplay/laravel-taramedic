<?php

namespace App\Enums\PerangkatPublik;

/**
 * menunggu → aktif (dipasangkan) ⇄ nonaktif ; semua → dicabut (final).
 * Pair ulang mengembalikan perangkat ke menunggu dengan kode baru.
 */
enum StatusPerangkatPublik: string
{
    case Menunggu = 'menunggu';
    case Aktif = 'aktif';
    case Nonaktif = 'nonaktif';
    case Dicabut = 'dicabut';

    public function label(): string
    {
        return match ($this) {
            self::Menunggu => 'Menunggu pairing',
            self::Aktif => 'Aktif',
            self::Nonaktif => 'Nonaktif',
            self::Dicabut => 'Akses dicabut',
        };
    }
}
