<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/** Master layanan: dibaca semua peran staf (pendaftaran, kasir, farmasi), diubah hanya admin. */
class MasterLayananPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(UserRole::Admin, UserRole::Dokter, UserRole::Perawat, UserRole::Farmasi);
    }

    public function manage(User $user): bool
    {
        return $user->hasRole(UserRole::Admin);
    }
}
