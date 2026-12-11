<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Master radiologi: dibaca peran klinis (dokter memilih pemeriksaan saat order),
 * diubah hanya admin.
 */
class RadiologyMasterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(UserRole::Admin, UserRole::Dokter, UserRole::Perawat);
    }

    public function manage(User $user): bool
    {
        return $user->hasRole(UserRole::Admin);
    }
}
