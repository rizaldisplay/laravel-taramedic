<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/** Master klinis (diagnosis ICD-10, referensi klinis, tindakan): dibaca peran klinis, diubah hanya admin. */
class MasterKlinisPolicy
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
