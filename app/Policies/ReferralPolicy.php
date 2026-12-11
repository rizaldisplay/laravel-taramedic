<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Referral;
use App\Models\User;

/**
 * Rujukan memuat diagnosis & ringkasan klinis (PHI). Admin, dokter, perawat;
 * farmasi tidak. Dokter menulis rujukan keluar; petugas mencatat rujukan masuk/status.
 */
class ReferralPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(UserRole::Admin, UserRole::Dokter, UserRole::Perawat);
    }

    public function view(User $user, Referral $referral): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function updateStatus(User $user, Referral $referral): bool
    {
        return $this->viewAny($user);
    }
}
