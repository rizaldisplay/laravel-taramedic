<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Master Data Farmasi (/api/master-farmasi/*): dibaca peran klinis (dokter meresepkan,
 * perawat & farmasi memakai katalog), diubah admin dan farmasi (apoteker).
 */
class FarmasiMasterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(UserRole::Admin, UserRole::Dokter, UserRole::Perawat, UserRole::Farmasi);
    }

    public function manage(User $user): bool
    {
        return $user->hasRole(UserRole::Admin, UserRole::Farmasi);
    }
}
