<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Poli;
use App\Models\User;

/**
 * Master Unit & Poli: daftar/opsi dipakai banyak modul (pendaftaran, SDMK, antrean), jadi semua
 * akun aktif boleh membaca. Membuat, mengubah, mengimpor = Superadmin/Admin Sistem.
 */
class UnitPoliPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive();
    }

    public function view(User $user, Poli $poli): bool
    {
        return $user->isActive();
    }

    public function create(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola());
    }

    public function update(User $user, Poli $poli): bool
    {
        return $this->create($user);
    }
}
