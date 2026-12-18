<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\MedicalAsset;
use App\Models\User;

/**
 * Persediaan > Alat Reusable (/api/alat-reusable).
 * Lihat & catat event lifecycle (sterilisasi, kalibrasi, mutasi, ...): pengelola, Farmasi, Pengadaan, Perawat.
 * Daftarkan & ubah data alat: pengelola, Farmasi, Pengadaan.
 */
class MedicalAssetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Farmasi, UserRole::Pengadaan, UserRole::Perawat]);
    }

    public function recordEvent(User $user, ?MedicalAsset $alat = null): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, ?MedicalAsset $alat = null): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Farmasi, UserRole::Pengadaan]);
    }
}
