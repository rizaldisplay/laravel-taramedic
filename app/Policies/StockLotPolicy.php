<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Persediaan > Saldo & Batch (/api/saldo-batch).
 * Baca & kelola (blokir lot, reservasi): Superadmin/Admin Sistem, Farmasi, Pengadaan.
 */
class StockLotPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Farmasi, UserRole::Pengadaan]);
    }

    public function manage(User $user): bool
    {
        return $this->viewAny($user);
    }
}
