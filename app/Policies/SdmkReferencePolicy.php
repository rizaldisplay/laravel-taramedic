<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\SdmkReference;
use App\Models\User;

/**
 * Referensi SDMK (Master Divisi & Jabatan). Pilihan dipakai formulir SDMK, jadi semua akun aktif boleh membaca;
 * menambah/mengubah/impor = Superadmin/Admin Sistem.
 */
class SdmkReferencePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive();
    }

    public function create(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola());
    }

    public function update(User $user, SdmkReference $ref): bool
    {
        return $this->create($user);
    }
}
