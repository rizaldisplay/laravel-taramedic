<?php

namespace App\Policies;

use App\Models\ApprovalRequest;
use App\Models\User;

/**
 * Kotak Persetujuan terbuka untuk semua peran (siapa pun bisa mengajukan atau
 * ditunjuk sebagai penyetuju). Detail hanya untuk yang terlibat (+ admin).
 * Hak memutuskan dicek per tahap di DecideApprovalRequest.
 */
class ApprovalRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role !== null;
    }

    public function view(User $user, ApprovalRequest $request): bool
    {
        return ApprovalRequest::query()->whereKey($request->id)->visibleTo($user)->exists();
    }
}
