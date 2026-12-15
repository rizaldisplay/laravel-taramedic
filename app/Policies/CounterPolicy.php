<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Counter;
use App\Models\User;

/**
 * Satu-satunya policy untuk model Counter (ditemukan otomatis dari nama model).
 * - operate/forceClaim: operasional antrean (panggil, klaim loket).
 * - viewAny/view/create/update: master Loket Pelayanan. Daftar dipakai pendaftaran & antrean, jadi semua
 *   akun aktif boleh membaca; mengubah = Superadmin/Admin Sistem.
 */
class CounterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive();
    }

    public function view(User $user, Counter $counter): bool
    {
        return $user->isActive();
    }

    public function create(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola());
    }

    public function update(User $user, Counter $counter): bool
    {
        return $this->create($user);
    }

    /**
     * Whether the user may operate (call/serve) this counter.
     */
    public function operate(User $user, Counter $counter): bool
    {
        if ($user->role->canAccessAdmin()) {
            return true;
        }

        if (! $user->role->canAccessOperator()) {
            return false;
        }

        return $counter->claimed_by_user_id === $user->id;
    }

    /**
     * Whether the user may forcibly claim a counter held by someone else.
     */
    public function forceClaim(User $user, Counter $counter): bool
    {
        return $user->role->canAccessAdmin();
    }
}
