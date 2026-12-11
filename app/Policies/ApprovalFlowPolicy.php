<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/** Alur persetujuan menentukan siapa yang berwenang: hanya admin yang mengatur. */
class ApprovalFlowPolicy
{
    public function manage(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }
}
