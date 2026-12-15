<?php

namespace App\Enums;

/**
 * Peran pengguna (kolom users.role). Nilainya harus sama dengan enum Role di frontend Next.js
 * (types/role.ts). Urutan case = urutan opsi di halaman Pengguna & Hak Akses.
 *
 * `admin` = Superadmin (nilai lama dipertahankan agar akun admin yang ada tetap berhak penuh);
 * hanya Superadmin yang menetapkan peran & status akun. Admin Sistem mengelola master data dan
 * konfigurasi, tetapi tidak mengelola pengguna.
 */
enum UserRole: string
{
    case Admin = 'admin';
    case Dokter = 'dokter';
    case AdminSistem = 'admin_sistem';
    case Pendaftaran = 'pendaftaran';
    case Farmasi = 'farmasi';
    case Pengadaan = 'pengadaan';
    case Perawat = 'perawat';
    case Kasir = 'kasir';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Superadmin',
            self::Dokter => 'Dokter',
            self::AdminSistem => 'Admin Sistem',
            self::Pendaftaran => 'Petugas Pendaftaran',
            self::Farmasi => 'Farmasi',
            self::Pengadaan => 'Pengelola Pembelian dan Pengadaan',
            self::Perawat => 'Perawat',
            self::Kasir => 'Kasir & Billing',
        };
    }

    /** Pengelola sistem (Superadmin + Admin Sistem): master data, konfigurasi, panel admin NAVA. */
    public function canAccessAdmin(): bool
    {
        return in_array($this, self::pengelola(), true);
    }

    /** Menetapkan peran, penempatan, dan status akun: hanya Superadmin. */
    public function canManageUsers(): bool
    {
        return $this === self::Admin;
    }

    /**
     * Akses panel operator antrean (loket). Sama dengan permissions.antrianPoli di frontend.
     */
    public function canAccessOperator(): bool
    {
        return in_array($this, [self::Admin, self::AdminSistem, self::Dokter, self::Perawat, self::Pendaftaran, self::Kasir], true);
    }

    /** @return list<self> */
    public static function pengelola(): array
    {
        return [self::Admin, self::AdminSistem];
    }

    /** Peran yang melayani pasien secara klinis (rekam medis, poli). @return list<self> */
    public static function klinis(): array
    {
        return [self::Admin, self::AdminSistem, self::Dokter, self::Perawat];
    }

    /** Peran yang mendaftarkan pasien & kunjungan. @return list<self> */
    public static function pendaftar(): array
    {
        return [self::Admin, self::AdminSistem, self::Perawat, self::Pendaftaran];
    }
}
