<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/** Master klinis (diagnosis ICD-10, referensi klinis, tindakan): dibaca peran klinis, diubah hanya admin. */
class MasterKlinisPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(...UserRole::klinis(), ...[UserRole::Pendaftaran, UserRole::Kasir]);
    }

    public function manage(User $user): bool
    {
        return $user->hasRole(...UserRole::pengelola());
    }
}
