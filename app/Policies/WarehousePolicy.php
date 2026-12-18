<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Persediaan > Gudang (/api/gudang).
 * Baca: Superadmin/Admin Sistem, Pengadaan, Farmasi. Ubah/arsip/hapus: Superadmin/Admin Sistem, Pengadaan.
 */
class WarehousePolicy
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
