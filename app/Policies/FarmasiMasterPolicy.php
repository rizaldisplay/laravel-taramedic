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
        return $user->hasRole(...UserRole::klinis(), ...[UserRole::Farmasi, UserRole::Pengadaan, UserRole::Kasir]);
    }

    public function manage(User $user): bool
    {
        return $user->hasRole(...UserRole::pengelola(), ...[UserRole::Farmasi]);
    }
}
