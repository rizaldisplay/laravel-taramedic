<?php

namespace App\Enums;

/**
 * Peran pengguna. Nilainya harus sama dengan enum Role di frontend Next.js
 * (types/role.ts): admin, dokter, perawat, farmasi.
 */
enum UserRole: string
{
    case Admin = 'admin';
    case Dokter = 'dokter';
    case Perawat = 'perawat';
    case Farmasi = 'farmasi';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrator',
            self::Dokter => 'Dokter',
            self::Perawat => 'Perawat',
            self::Farmasi => 'Farmasi',
        };
    }

    public function canAccessAdmin(): bool
    {
        return $this === self::Admin;
    }

    /**
     * Akses panel operator antrean. Sama dengan permissions.antrianPoli di frontend.
     */
    public function canAccessOperator(): bool
    {
        return in_array($this, [self::Admin, self::Dokter, self::Perawat], true);
    }
}
