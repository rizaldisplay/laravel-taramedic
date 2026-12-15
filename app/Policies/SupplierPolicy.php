<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Pemasok & Mapping Produk Pemasok (/api/pemasok/*), dipakai juga untuk SupplierProduct.
 * Baca: Superadmin/Admin Sistem, Pengelola Pembelian dan Pengadaan, Farmasi.
 * Ubah: Superadmin/Admin Sistem, Pengelola Pembelian dan Pengadaan.
 */
class SupplierPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Pengadaan, UserRole::Farmasi]);
    }

    public function manage(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Pengadaan]);
    }
}
